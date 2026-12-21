<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\EventListener;

use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionMechanism;
use Sentry\SentryBundle\Messenger\SentryTraceStamp;
use Sentry\SentryBundle\Sentry;
use Sentry\SentrySdk;
use Sentry\State\IsolationScope;
use Sentry\Tracing\PropagationContext;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionSource;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

final class MessengerListener
{
    /**
     * @var Sentry
     */
    private $sentry;

    /**
     * @var bool Whether to capture errors thrown while processing a message that
     *           will be retried
     */
    private $captureSoftFails;

    /**
     * @var bool when this is enabled, each message is wrapped in its own runtime context
     */
    private $isolateContextByMessage;

    /**
     * @var ConsoleListener|null
     */
    private $consoleListener;

    /**
     * @var WorkerMessageReceivedEvent|null
     */
    private $receivedEvent;

    /**
     * @var int Number of message scopes pushed while reusing an existing context
     */
    private $pushedScopes = 0;

    /**
     * @var bool Whether the listener owns the currently active runtime context
     */
    private $ownsActiveContext = false;

    /**
     * @var bool Whether to continue the trace of the dispatching code and record a transaction for each handled message
     */
    private $traceMessages;

    /**
     * The transactions of the messages that are being handled, by the object ID of their message.
     *
     * @var array<int, array{transaction: Transaction, previousSpan: Span|null, previousPropagationContext: PropagationContext}>
     */
    private $messageTransactions = [];

    /**
     * @param bool $captureSoftFails        Whether to capture errors thrown while processing a message that will be retried
     * @param bool $isolateContextByMessage Whether messages should have isolated runtime contexts
     * @param bool $traceMessages           Whether to continue the trace of the dispatching code and record a transaction for each handled message
     */
    public function __construct(Sentry $sentry, bool $captureSoftFails = true, bool $isolateContextByMessage = true, ?ConsoleListener $consoleListener = null, bool $traceMessages = false)
    {
        $this->sentry = $sentry;
        $this->captureSoftFails = $captureSoftFails;
        $this->isolateContextByMessage = $isolateContextByMessage;
        $this->consoleListener = $consoleListener;
        $this->traceMessages = $traceMessages;
    }

    /**
     * This method is called for each message that failed to be handled.
     *
     * @param WorkerMessageFailedEvent $event The event
     */
    public function handleWorkerMessageFailedEvent(WorkerMessageFailedEvent $event): void
    {
        $shouldFlushClient = true;

        try {
            if (!$this->captureSoftFails && $event->willRetry()) {
                $shouldFlushClient = false;

                return;
            }

            $this->sentry->withIsolationScope(function (IsolationScope $scope) use ($event): void {
                $envelope = $event->getEnvelope();
                $exception = $event->getThrowable();
                $messageTransaction = $this->messageTransactions[spl_object_id($envelope->getMessage())] ?? null;

                // With batch handlers, the transaction of another message can be the active span
                if (null !== $messageTransaction) {
                    $scope->setSpan($messageTransaction['transaction']);
                }

                $scope->setTag('messenger.receiver_name', $event->getReceiverName());
                $scope->setTag('messenger.message_class', \get_class($envelope->getMessage()));

                /** @var BusNameStamp|null $messageBusStamp */
                $messageBusStamp = $envelope->last(BusNameStamp::class);

                if (null !== $messageBusStamp) {
                    $scope->setTag('messenger.message_bus', $messageBusStamp->getBusName());
                }

                $this->captureException($exception, $event->willRetry());
            });
        } finally {
            $this->finishMessageHandling($event->getEnvelope(), $shouldFlushClient, SpanStatus::internalError());
        }
    }

    /**
     * This method is called for each handled message.
     *
     * @param WorkerMessageHandledEvent $event The event
     */
    public function handleWorkerMessageHandledEvent(WorkerMessageHandledEvent $event): void
    {
        $this->finishMessageHandling($event->getEnvelope(), true, SpanStatus::ok());
    }

    /**
     * Start isolation before other listeners can add data to the message scope.
     */
    public function handleWorkerMessageReceivedEvent(WorkerMessageReceivedEvent $event): void
    {
        if (!$this->isolateContextByMessage && !$this->traceMessages) {
            return;
        }

        $this->receivedEvent = $event;

        if ($this->isolateContextByMessage) {
            $this->startMessageScope();
        }

        if ($this->traceMessages) {
            $this->startMessageTransaction($event);
        }
    }

    /**
     * Messenger skips both completion events when a later listener calls shouldHandle(false).
     * The worker dispatches this event after all listeners have made their decision.
     *
     * @internal
     */
    public function handleWorkerRunningEvent(WorkerRunningEvent $event): void
    {
        if (null === $this->receivedEvent || $event->isWorkerIdle()) {
            return;
        }

        $receivedEvent = $this->receivedEvent;
        $this->receivedEvent = null;

        if (!$receivedEvent->shouldHandle()) {
            $this->endMessageTransaction($receivedEvent->getEnvelope(), null);
            $this->closeMessageScope();
        }
    }

    /**
     * Creates Sentry events from the given exception.
     *
     * Unpacks multiple exceptions wrapped in a HandlerFailedException and notifies
     * Sentry of each individual exception.
     *
     * If the message will be retried the exceptions will be marked as handled
     * in Sentry.
     */
    private function captureException(\Throwable $exception, bool $willRetry): void
    {
        if ($exception instanceof WrappedExceptionsInterface) {
            $exception = $exception->getWrappedExceptions();
        } elseif ($exception instanceof HandlerFailedException && method_exists($exception, 'getNestedExceptions')) {
            $exception = $exception->getNestedExceptions();
        } elseif ($exception instanceof DelayedMessageHandlingException && method_exists($exception, 'getExceptions')) { // @phpstan-ignore instanceof.alwaysFalse, booleanAnd.alwaysFalse (Symfony < 6.4 compatibility)
            $exception = $exception->getExceptions();
        }

        if (\is_array($exception)) {
            foreach ($exception as $nestedException) {
                $this->captureException($nestedException, $willRetry);
            }

            return;
        }

        $hint = EventHint::fromArray([
            'exception' => $exception,
            'mechanism' => new ExceptionMechanism(ExceptionMechanism::TYPE_GENERIC, $willRetry),
        ]);

        $this->sentry->captureEvent(Event::createEvent(), $hint);
    }

    private function startMessageScope(): void
    {
        $scope = new IsolationScope();
        SentrySdk::startContext($scope);
        if ($scope === SentrySdk::getIsolationScope()) {
            $this->ownsActiveContext = true;

            if (null !== $this->consoleListener) {
                $this->consoleListener->applyCommandContext($scope);
            }

            return;
        }

        // startContext() reuses an active context. Push a copy of its isolation scope so the message data does not leak into it.
        $this->sentry->pushIsolationScope();
        ++$this->pushedScopes;
    }

    /**
     * Starts a transaction for the message that continues the trace of the code that dispatched it.
     */
    private function startMessageTransaction(WorkerMessageReceivedEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $previousSpan = $this->sentry->getSpan();
        $previousPropagationContext = $this->sentry->getIsolationScope()->getPropagationContext();

        /** @var SentryTraceStamp|null $traceStamp */
        $traceStamp = $envelope->last(SentryTraceStamp::class);

        $context = $this->sentry->continueTrace(
            null !== $traceStamp ? $traceStamp->getSentryTrace() : '',
            null !== $traceStamp ? $traceStamp->getBaggage() : ''
        );

        $data = [
            'messaging.system' => 'symfony',
            'messaging.destination.name' => $event->getReceiverName(),
        ];

        /** @var TransportMessageIdStamp|null $transportMessageIdStamp */
        $transportMessageIdStamp = $envelope->last(TransportMessageIdStamp::class);

        $messageId = null !== $transportMessageIdStamp ? $transportMessageIdStamp->getId() : null;

        if (\is_string($messageId) || \is_int($messageId)) {
            $data['messaging.message.id'] = (string) $messageId;
        }

        /** @var RedeliveryStamp|null $redeliveryStamp */
        $redeliveryStamp = $envelope->last(RedeliveryStamp::class);
        $data['messaging.message.retry.count'] = null !== $redeliveryStamp ? $redeliveryStamp->getRetryCount() : 0;

        // A redelivered message was published before its earlier attempts and retry delays
        if (null === $redeliveryStamp && null !== $traceStamp && null !== $traceStamp->getPublishedAt()) {
            $data['messaging.message.receive.latency'] = max(0, (int) round((microtime(true) - $traceStamp->getPublishedAt()) * 1000));
        }

        $context->setOp('queue.process');
        $context->setOrigin('auto.queue');
        $context->setName(\get_class($envelope->getMessage()));
        $context->setSource(TransactionSource::task());
        $context->setData($data);

        $transaction = $this->sentry->startTransaction($context);
        $this->sentry->setSpan($transaction);

        $this->messageTransactions[spl_object_id($envelope->getMessage())] = [
            'transaction' => $transaction,
            'previousSpan' => $previousSpan,
            'previousPropagationContext' => $previousPropagationContext,
        ];
    }

    /**
     * Finishes the transaction of the message with the given status, or without sending it when the status is null.
     */
    private function endMessageTransaction(Envelope $envelope, ?SpanStatus $status): void
    {
        $id = spl_object_id($envelope->getMessage());

        if (!isset($this->messageTransactions[$id])) {
            return;
        }

        $messageTransaction = $this->messageTransactions[$id];
        unset($this->messageTransactions[$id]);

        $transaction = $messageTransaction['transaction'];

        if (null !== $status) {
            $transaction->setStatus($status);
        } else {
            // Finish the discarded transaction without sending it, so the profiler releases it
            $transaction->setSampled(false);
        }

        $transaction->finish();

        // Without an isolated scope for the message, the trace of the message would leak into the next one
        if ($transaction === $this->sentry->getSpan()) {
            $this->sentry->setSpan($messageTransaction['previousSpan']);
            $this->sentry->getIsolationScope()->setPropagationContext($messageTransaction['previousPropagationContext']);

            return;
        }

        // Batch handlers acknowledge messages out of order. A message received after this one must not restore its finished transaction.
        foreach ($this->messageTransactions as $otherId => $otherMessageTransaction) {
            if ($transaction === $otherMessageTransaction['previousSpan']) {
                $this->messageTransactions[$otherId]['previousSpan'] = $messageTransaction['previousSpan'];
                $this->messageTransactions[$otherId]['previousPropagationContext'] = $messageTransaction['previousPropagationContext'];
            }
        }
    }

    private function finishMessageHandling(Envelope $envelope, bool $shouldFlushClient, SpanStatus $status): void
    {
        $this->receivedEvent = null;
        $this->endMessageTransaction($envelope, $status);
        $this->closeMessageScope();

        if (!$this->isolateContextByMessage && $shouldFlushClient) {
            $this->flushClient();
        }
    }

    private function closeMessageScope(): void
    {
        if ($this->pushedScopes > 0) {
            --$this->pushedScopes;
            $this->sentry->popIsolationScope();

            return;
        }

        if ($this->ownsActiveContext) {
            $this->ownsActiveContext = false;
            SentrySdk::endContext();
        }
    }

    private function flushClient(): void
    {
        $this->sentry->getClient()->flush();
    }
}
