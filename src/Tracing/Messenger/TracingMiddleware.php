<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tracing\Messenger;

use Sentry\SentryBundle\Messenger\SentryTraceStamp;
use Sentry\SentryBundle\Sentry;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanStatus;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;

if (!interface_exists(MiddlewareInterface::class)) {
    return;
}

/**
 * Records a `queue.publish` span for each message that is sent to a transport, and adds
 * the trace to the message, so the worker that handles it continues the trace.
 *
 * The bundle adds this middleware before the `send_message` middleware of every bus.
 *
 * @internal
 */
final class TracingMiddleware implements MiddlewareInterface
{
    /**
     * @var Sentry
     */
    private $sentry;

    /**
     * @var bool
     */
    private $enabled;

    /**
     * @var SendersLocatorInterface|null
     */
    private $sendersLocator;

    /**
     * The messages that this middleware is dispatching, innermost last, with their `queue.publish` span once it started.
     * A handler can dispatch the same message object again while it is being sent, so the span belongs to the dispatch.
     *
     * @var list<array{id: int, span: Span|null, parentSpan: Span|null}>
     */
    private $dispatches = [];

    public function __construct(Sentry $sentry, bool $enabled = true, ?SendersLocatorInterface $sendersLocator = null)
    {
        $this->sentry = $sentry;
        $this->enabled = $enabled;
        $this->sendersLocator = $sendersLocator;
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        // A received message is being handled, not sent
        if (!$this->enabled || null !== $envelope->last(ReceivedStamp::class)) {
            return $stack->next()->handle($envelope, $stack);
        }

        $this->dispatches[] = ['id' => spl_object_id($envelope->getMessage()), 'span' => null, 'parentSpan' => null];

        try {
            $envelope = $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $exception) {
            $this->finishPublishSpan(array_pop($this->dispatches), null);

            throw $exception;
        }

        $this->finishPublishSpan(array_pop($this->dispatches), $envelope);

        return $envelope;
    }

    /**
     * Messenger dispatches this event right before it sends a message to its transports.
     */
    public function handleSendMessageToTransportsEvent(SendMessageToTransportsEvent $event): void
    {
        if (!$this->enabled || !$this->isSentToQueue($event)) {
            return;
        }

        $envelope = $event->getEnvelope();
        $dispatch = \count($this->dispatches) - 1;
        $parentSpan = $this->sentry->getSpan();

        // Only start the span when this middleware finishes it, which it does not for buses without it
        if (
            $dispatch >= 0
            && spl_object_id($envelope->getMessage()) === $this->dispatches[$dispatch]['id']
            && null === $this->dispatches[$dispatch]['span']
            && null !== $parentSpan
            && true === $parentSpan->getSampled()
        ) {
            $span = $parentSpan->startChild(
                SpanContext::make()
                    ->setOp('queue.publish')
                    ->setOrigin('auto.queue')
                    ->setDescription(\get_class($envelope->getMessage()))
                    ->setData(['messaging.system' => 'symfony'])
            );

            $this->sentry->setSpan($span);
            $this->dispatches[$dispatch]['span'] = $span;
            $this->dispatches[$dispatch]['parentSpan'] = $parentSpan;
        }

        $sentryTrace = $this->sentry->getTraceparent();

        if ('' === $sentryTrace) {
            return;
        }

        $event->setEnvelope(
            $envelope
                ->withoutAll(SentryTraceStamp::class)
                ->with(new SentryTraceStamp($sentryTrace, $this->sentry->getBaggage(), microtime(true)))
        );
    }

    /**
     * Whether the message goes to a transport that a worker consumes, and not only to `sync://`.
     */
    private function isSentToQueue(SendMessageToTransportsEvent $event): bool
    {
        if (method_exists($event, 'getSenders')) {
            $senders = $event->getSenders();
        } elseif (null !== $this->sendersLocator) {
            $senders = $this->sendersLocator->getSenders($event->getEnvelope());
        } else {
            return true;
        }

        $hasSenders = false;

        foreach ($senders as $sender) {
            if (!$sender instanceof SyncTransport) {
                return true;
            }

            $hasSenders = true;
        }

        return !$hasSenders;
    }

    /**
     * Finishes the `queue.publish` span of the dispatch, with the given envelope that was sent, or
     * null when sending it failed.
     *
     * @param array{id: int, span: Span|null, parentSpan: Span|null}|null $dispatch
     */
    private function finishPublishSpan(?array $dispatch, ?Envelope $envelope): void
    {
        if (null === $dispatch || null === $dispatch['span']) {
            return;
        }

        $span = $dispatch['span'];
        $parentSpan = $dispatch['parentSpan'];

        if (null === $envelope) {
            $span->setStatus(SpanStatus::internalError());
        } else {
            $span->setStatus(SpanStatus::ok());
            $span->setData($this->getSentData($envelope));
        }

        $span->finish();

        if ($span === $this->sentry->getSpan()) {
            $this->sentry->setSpan($parentSpan);
        }
    }

    /**
     * @return array<string, string>
     */
    private function getSentData(Envelope $envelope): array
    {
        $data = [];

        // No worker consumes `sync://`, so it is not a destination
        $sentStamps = array_values(array_filter($envelope->all(SentStamp::class), static function ($stamp): bool {
            return $stamp instanceof SentStamp && SyncTransport::class !== $stamp->getSenderClass();
        }));
        $transportMessageIdStamps = $envelope->all(TransportMessageIdStamp::class);

        // Workers report each transport separately, so the span describes the send to the first transport only
        $sentStamp = $sentStamps[0] ?? null;

        if ($sentStamp instanceof SentStamp) {
            $data['messaging.destination.name'] = $sentStamp->getSenderAlias() ?? $sentStamp->getSenderClass();
        }

        // Each transport may add a message ID. Only when all of them did, the first ID belongs to the first transport.
        $transportMessageIdStamp = \count($transportMessageIdStamps) === \count($sentStamps) ? ($transportMessageIdStamps[0] ?? null) : null;
        $messageId = $transportMessageIdStamp instanceof TransportMessageIdStamp ? $transportMessageIdStamp->getId() : null;

        if (\is_string($messageId) || \is_int($messageId)) {
            $data['messaging.message.id'] = (string) $messageId;
        }

        return $data;
    }
}
