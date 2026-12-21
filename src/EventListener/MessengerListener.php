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
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;

use function Sentry\continueTrace;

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
     * @param bool $captureSoftFails        Whether to capture errors thrown while processing a message that will be retried
     * @param bool $isolateContextByMessage Whether messages should have isolated runtime contexts
     */
    public function __construct(Sentry $sentry, bool $captureSoftFails = true, bool $isolateContextByMessage = true, ?ConsoleListener $consoleListener = null)
    {
        $this->sentry = $sentry;
        $this->captureSoftFails = $captureSoftFails;
        $this->isolateContextByMessage = $isolateContextByMessage;
        $this->consoleListener = $consoleListener;
    }

    /**
     * Attaches the current Sentry trace propagation headers to messages sent to async transports.
     */
    public function handleSendMessageToTransportsEvent(SendMessageToTransportsEvent $event): void
    {
        if (!$this->hasAsyncSenders($event)) {
            return;
        }

        $sentryTrace = $this->sentry->getTraceparent();
        $baggage = $this->sentry->getBaggage();

        if ('' === $sentryTrace && '' === $baggage) {
            return;
        }

        $event->setEnvelope(
            $event->getEnvelope()
                ->withoutAll(SentryTraceStamp::class)
                ->with(new SentryTraceStamp($sentryTrace, $baggage))
        );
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
            $this->finishMessageHandling($shouldFlushClient);
        }
    }

    /**
     * This method is called for each handled message.
     *
     * @param WorkerMessageHandledEvent $event The event
     */
    public function handleWorkerMessageHandledEvent(WorkerMessageHandledEvent $event): void
    {
        $this->finishMessageHandling(true);
    }

    /**
     * Start isolation before other listeners can add data to the message scope.
     */
    public function handleWorkerMessageReceivedEvent(WorkerMessageReceivedEvent $event): void
    {
        /** @var SentryTraceStamp|null $traceStamp */
        $traceStamp = $event->getEnvelope()->last(SentryTraceStamp::class);

        if (!$this->isolateContextByMessage) {
            $this->continueMessageTrace($traceStamp, true);

            return;
        }

        $this->receivedEvent = $event;

        $scope = new IsolationScope();
        SentrySdk::startContext($scope);
        if ($scope === SentrySdk::getIsolationScope()) {
            $this->ownsActiveContext = true;

            if (null !== $this->consoleListener) {
                $this->consoleListener->applyCommandContext($scope);
            }

            $this->continueMessageTrace($traceStamp, false);

            return;
        }

        // startContext() reuses an active context. Push a copy of its isolation scope so the message data does not leak into it.
        $this->sentry->pushIsolationScope();
        ++$this->pushedScopes;
        SentrySdk::getIsolationScope()->setSpan(null);
        $this->continueMessageTrace($traceStamp, true);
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

    private function finishMessageHandling(bool $shouldFlushClient): void
    {
        $this->receivedEvent = null;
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

    private function continueMessageTrace(?SentryTraceStamp $traceStamp, bool $resetWhenMissing): void
    {
        if (null !== $traceStamp) {
            continueTrace($traceStamp->getSentryTrace(), $traceStamp->getBaggage());

            return;
        }

        if ($resetWhenMissing) {
            SentrySdk::getIsolationScope()->setPropagationContext(PropagationContext::fromDefaults());
        }
    }

    private function hasAsyncSenders(SendMessageToTransportsEvent $event): bool
    {
        if (!method_exists($event, 'getSenders')) {
            return true;
        }

        foreach ($event->getSenders() as $sender) {
            if (!$sender instanceof SyncTransport) {
                return true;
            }
        }

        return false;
    }
}
