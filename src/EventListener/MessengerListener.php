<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\EventListener;

use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionMechanism;
use Sentry\SentrySdk;
use Sentry\State\HubInterface;
use Sentry\State\Scope;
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
     * @var HubInterface The current hub
     */
    private $hub;

    /**
     * @var bool Whether to capture errors thrown while processing a message that
     *           will be retried
     */
    private $captureSoftFails;

    /**
     * @var bool Whether to isolate breadcrumbs in a scope for each message
     */
    private $isolateBreadcrumbsByMessage;

    /**
     * @var bool when this is enabled, each message is wrapped in its own runtime context
     */
    private $isolateContextByMessage;

    /**
     * @var WorkerMessageReceivedEvent|null
     */
    private $receivedEvent;

    /**
     * @var bool Whether the listener started a new context for the currently received message
     */
    private $startedContextForReceivedMessage = false;

    /**
     * @var bool Whether the listener owns the currently active runtime context
     */
    private $ownsActiveContext = false;

    /**
     * @param HubInterface $hub                         The current hub
     * @param bool         $captureSoftFails            Whether to capture errors thrown
     *                                                  while processing a message that
     *                                                  will be retried
     * @param bool         $isolateBreadcrumbsByMessage Whether messages should have isolated breadcrumbs
     * @param bool         $isolateContextByMessage     Whether messages should have isolated runtime contexts
     */
    public function __construct(HubInterface $hub, bool $captureSoftFails = true, bool $isolateBreadcrumbsByMessage = false, bool $isolateContextByMessage = false)
    {
        $this->hub = $hub;
        $this->captureSoftFails = $captureSoftFails;
        $this->isolateBreadcrumbsByMessage = $isolateBreadcrumbsByMessage;
        $this->isolateContextByMessage = $isolateContextByMessage;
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

            $this->hub->withScope(function (Scope $scope) use ($event): void {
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
        if (!$this->isolateContextByMessage && !$this->isolateBreadcrumbsByMessage) {
            return;
        }

        $this->receivedEvent = $event;

        if ($this->isolateContextByMessage) {
            // startContext() is a no-op if another context is already active.
            $previousHub = SentrySdk::getCurrentHub();
            SentrySdk::startContext();
            $this->startedContextForReceivedMessage = $previousHub !== SentrySdk::getCurrentHub();

            if ($this->startedContextForReceivedMessage) {
                $this->ownsActiveContext = true;
            }
        }

        if ($this->isolateBreadcrumbsByMessage) {
            $this->hub->pushScope();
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
        $startedContext = $this->startedContextForReceivedMessage;
        $this->receivedEvent = null;
        $this->startedContextForReceivedMessage = false;

        if (!$receivedEvent->shouldHandle()) {
            $this->closeMessageScope($startedContext);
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
        } elseif ($exception instanceof DelayedMessageHandlingException && method_exists($exception, 'getExceptions')) {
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

        $this->hub->captureEvent(Event::createEvent(), $hint);
    }

    private function finishMessageHandling(bool $shouldFlushClient): void
    {
        $this->receivedEvent = null;
        $this->startedContextForReceivedMessage = false;
        $this->closeMessageScope($this->ownsActiveContext);

        if (!$this->isolateContextByMessage && $shouldFlushClient) {
            $this->flushClient();
        }
    }

    private function closeMessageScope(bool $endContext): void
    {
        if ($this->isolateBreadcrumbsByMessage) {
            $this->hub->popScope();
        }

        if ($endContext) {
            $this->ownsActiveContext = false;
            SentrySdk::endContext();
        }
    }

    private function flushClient(): void
    {
        $client = $this->hub->getClient();

        if (null !== $client) {
            $client->flush();
        }
    }
}
