<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\EventListener;

use Sentry\SentryBundle\Sentry;
use Sentry\State\IsolationScope;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\TransactionContext;
use Sentry\Tracing\TransactionSource;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\AbstractWorkerMessageEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SerializedMessageStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

/**
 * Starts a `queue.process` transaction (or child span) for each message consumed by a Messenger worker.
 *
 * @internal
 */
final class TracingMessengerListener
{
    /**
     * @var Sentry
     */
    private $sentry;

    /**
     * @var bool Whether tracing is enabled, which is only known at runtime if it is set by an env var
     */
    private $enabled;

    /**
     * @var \SplObjectStorage<object, array{0: Span, 1: Span|null, 2: IsolationScope}>
     */
    private $spans;

    /**
     * @var WorkerMessageReceivedEvent|null
     */
    private $receivedEvent;

    public function __construct(Sentry $sentry, bool $enabled = true)
    {
        $this->sentry = $sentry;
        $this->enabled = $enabled;
        $this->spans = new \SplObjectStorage();
    }

    public function handleWorkerMessageReceivedEvent(WorkerMessageReceivedEvent $event): void
    {
        if (!$this->enabled || !$event->shouldHandle()) {
            return;
        }

        $this->receivedEvent = $event;

        $envelope = $event->getEnvelope();
        $message = $envelope->getMessage();
        $scope = $this->sentry->getIsolationScope();
        $parentSpan = $scope->getSpan();
        $messageClass = \get_class($message);
        $data = $this->getSpanData($envelope, $event->getReceiverName());

        if (null === $parentSpan) {
            $context = TransactionContext::make()
                ->setOp('queue.process')
                ->setOrigin('auto.queue')
                ->setName($messageClass)
                ->setSource(TransactionSource::task())
                ->setData($data);

            $propagationContext = $scope->getPropagationContext();
            if (!$propagationContext->hasIncomingTrace()) {
                $context->setTraceId($propagationContext->getTraceId());
                if (null !== $propagationContext->getSampleRand()) {
                    $context->getMetadata()->setSampleRand($propagationContext->getSampleRand());
                }
            }

            $span = $this->sentry->startTransaction($context);
        } else {
            $span = $parentSpan->startChild(
                SpanContext::make()
                    ->setOp('queue.process')
                    ->setOrigin('auto.queue')
                    ->setDescription($messageClass)
                    ->setData($data)
            );
        }

        $scope->setSpan($span);

        $this->spans[$message] = [$span, $parentSpan, $scope];
    }

    public function handleWorkerMessageHandledEvent(WorkerMessageHandledEvent $event): void
    {
        $message = $this->getTrackedMessage($event);
        $this->receivedEvent = null;

        if (null === $message) {
            return;
        }

        [$span, $parentSpan, $scope] = $this->spans[$message];
        unset($this->spans[$message]);

        $span->setStatus(SpanStatus::ok());
        $span->finish();
        $scope->setSpan($parentSpan);
    }

    public function handleWorkerMessageFailedEvent(WorkerMessageFailedEvent $event): void
    {
        $message = $this->getTrackedMessage($event);

        if (null === $message) {
            return;
        }

        [$span] = $this->spans[$message];

        $span->setStatus(SpanStatus::internalError());
        $span->finish();
    }

    /**
     * Restores the previous span after MessengerListener has captured the failure event.
     */
    public function cleanupFailedMessageSpan(WorkerMessageFailedEvent $event): void
    {
        $message = $this->getTrackedMessage($event);
        $this->receivedEvent = null;

        if (null === $message) {
            return;
        }

        [, $parentSpan, $scope] = $this->spans[$message];
        unset($this->spans[$message]);

        $scope->setSpan($parentSpan);
    }

    /**
     * Drops unfinished spans when a later listener calls shouldHandle(false).
     */
    public function handleWorkerRunningEvent(WorkerRunningEvent $event): void
    {
        if (null === $this->receivedEvent || $event->isWorkerIdle()) {
            return;
        }

        $receivedEvent = $this->receivedEvent;
        $this->receivedEvent = null;

        if ($receivedEvent->shouldHandle()) {
            return;
        }

        $message = $receivedEvent->getEnvelope()->getMessage();

        if (!isset($this->spans[$message])) {
            return;
        }

        [, $parentSpan, $scope] = $this->spans[$message];
        unset($this->spans[$message]);

        $scope->setSpan($parentSpan);
    }

    private function getTrackedMessage(AbstractWorkerMessageEvent $event): ?object
    {
        $message = $event->getEnvelope()->getMessage();

        // A middleware can replace the message, use the received one in that case
        if (!isset($this->spans[$message]) && null !== $this->receivedEvent) {
            $message = $this->receivedEvent->getEnvelope()->getMessage();
        }

        return isset($this->spans[$message]) ? $message : null;
    }

    /**
     * @return array<string, int|string>
     */
    private function getSpanData(Envelope $envelope, string $receiverName): array
    {
        $data = [
            'messaging.destination.name' => $receiverName,
            'messaging.message.retry.count' => RedeliveryStamp::getRetryCountFromEnvelope($envelope),
        ];

        /** @var TransportMessageIdStamp|null $messageIdStamp */
        $messageIdStamp = $envelope->last(TransportMessageIdStamp::class);
        if (null !== $messageIdStamp) {
            $messageId = $messageIdStamp->getId();
            if (\is_scalar($messageId) || (\is_object($messageId) && method_exists($messageId, '__toString'))) {
                $data['messaging.message.id'] = (string) $messageId;
            }
        }

        if (class_exists(SerializedMessageStamp::class)) {
            /** @var SerializedMessageStamp|null $serializedMessageStamp */
            $serializedMessageStamp = $envelope->last(SerializedMessageStamp::class);
            if (null !== $serializedMessageStamp) {
                $data['messaging.message.body.size'] = \strlen($serializedMessageStamp->getSerializedMessage());
            }
        }

        return $data;
    }
}
