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
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;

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
     * @var bool Whether to continue the trace of the dispatching code while each message is handled
     */
    private $traceMessages;

    /**
     * The traces of the messages that are being handled, by the object ID of their message.
     *
     * @var array<int, array{propagationContext: PropagationContext, previousPropagationContext: PropagationContext}>
     */
    private $messageTraces = [];

    /**
     * @param bool $captureSoftFails        Whether to capture errors thrown while processing a message that will be retried
     * @param bool $isolateContextByMessage Whether messages should have isolated runtime contexts
     * @param bool $traceMessages           Whether to continue the trace of the dispatching code while each message is handled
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
                $messageTrace = $this->messageTraces[spl_object_id($envelope->getMessage())] ?? null;

                // With batch handlers, the trace of another message can be the active one
                if (null !== $messageTrace) {
                    $scope->setPropagationContext($messageTrace['propagationContext']);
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
            $this->finishMessageHandling($event->getEnvelope(), $shouldFlushClient);
        }
    }

    /**
     * This method is called for each handled message.
     *
     * @param WorkerMessageHandledEvent $event The event
     */
    public function handleWorkerMessageHandledEvent(WorkerMessageHandledEvent $event): void
    {
        $this->finishMessageHandling($event->getEnvelope(), true);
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
            $this->continueMessageTrace($event->getEnvelope());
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
            $this->endMessageTrace($receivedEvent->getEnvelope());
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
     * Continues the trace of the code that dispatched the message, or starts a new one when the message has none.
     */
    private function continueMessageTrace(Envelope $envelope): void
    {
        $previousPropagationContext = $this->sentry->getIsolationScope()->getPropagationContext();

        /** @var SentryTraceStamp|null $traceStamp */
        $traceStamp = $envelope->last(SentryTraceStamp::class);

        $this->sentry->continueTrace(
            null !== $traceStamp ? $traceStamp->getSentryTrace() : '',
            null !== $traceStamp ? $traceStamp->getBaggage() : ''
        );

        $this->messageTraces[spl_object_id($envelope->getMessage())] = [
            'propagationContext' => $this->sentry->getIsolationScope()->getPropagationContext(),
            'previousPropagationContext' => $previousPropagationContext,
        ];
    }

    private function endMessageTrace(Envelope $envelope): void
    {
        $id = spl_object_id($envelope->getMessage());

        if (!isset($this->messageTraces[$id])) {
            return;
        }

        $messageTrace = $this->messageTraces[$id];
        unset($this->messageTraces[$id]);

        // Without an isolated scope for the message, the trace of the message would leak into the next one
        if ($messageTrace['propagationContext'] === $this->sentry->getIsolationScope()->getPropagationContext()) {
            $this->sentry->getIsolationScope()->setPropagationContext($messageTrace['previousPropagationContext']);

            return;
        }

        // Batch handlers acknowledge messages out of order. A message received after this one must not restore its trace.
        foreach ($this->messageTraces as $otherId => $otherMessageTrace) {
            if ($messageTrace['propagationContext'] === $otherMessageTrace['previousPropagationContext']) {
                $this->messageTraces[$otherId]['previousPropagationContext'] = $messageTrace['previousPropagationContext'];
            }
        }
    }

    private function finishMessageHandling(Envelope $envelope, bool $shouldFlushClient): void
    {
        $this->receivedEvent = null;
        $this->endMessageTrace($envelope);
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
