<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tracing\Messenger;

use Sentry\SentryBundle\Messenger\SentryTraceStamp;
use Sentry\SentryBundle\Sentry;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanStatus;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

if (!interface_exists(SenderInterface::class)) {
    return;
}

/**
 * Wraps an async Messenger sender to record `queue.publish` spans and link downstream consumers to them.
 *
 * @internal
 */
final class TraceableSender implements SenderInterface
{
    /**
     * @var SenderInterface
     */
    private $decorated;

    /**
     * @var Sentry
     */
    private $sentry;

    /**
     * @var string
     */
    private $destinationName;

    public function __construct(SenderInterface $decorated, Sentry $sentry, string $destinationName)
    {
        $this->decorated = $decorated;
        $this->sentry = $sentry;
        $this->destinationName = $destinationName;
    }

    /**
     * {@inheritdoc}
     */
    public function send(Envelope $envelope): Envelope
    {
        $envelope = $this->normalizeSentStamp($envelope);
        $parentSpan = $this->sentry->getSpan();

        if (null === $parentSpan || !$parentSpan->getSampled()) {
            return $this->decorated->send($envelope);
        }

        $childSpan = $parentSpan->startChild(
            SpanContext::make()
                ->setOp('queue.publish')
                ->setOrigin('auto.queue')
                ->setDescription(\get_class($envelope->getMessage()))
                ->setData([
                    'messaging.destination.name' => $this->destinationName,
                ])
        );

        $this->sentry->setSpan($childSpan);

        $envelope = $envelope
            ->withoutAll(SentryTraceStamp::class)
            ->with(new SentryTraceStamp($childSpan->toTraceparent(), $childSpan->toBaggage()));

        try {
            $sentEnvelope = $this->decorated->send($envelope);

            /** @var TransportMessageIdStamp|null $messageIdStamp */
            $messageIdStamp = $sentEnvelope->last(TransportMessageIdStamp::class);
            // The envelope can already contain the ID of another transport that the message was sent to before
            if (null !== $messageIdStamp && $messageIdStamp !== $envelope->last(TransportMessageIdStamp::class)) {
                $messageId = $messageIdStamp->getId();
                if (\is_scalar($messageId) || (\is_object($messageId) && method_exists($messageId, '__toString'))) {
                    $childSpan->setData(['messaging.message.id' => (string) $messageId]);
                }
            }

            $childSpan->setStatus(SpanStatus::ok());

            return $sentEnvelope;
        } catch (\Throwable $exception) {
            $childSpan->setStatus(SpanStatus::internalError());

            throw $exception;
        } finally {
            $childSpan->finish();
            $this->sentry->setSpan($parentSpan);
        }
    }

    private function normalizeSentStamp(Envelope $envelope): Envelope
    {
        $sentStamps = $envelope->all(SentStamp::class);
        if ([] === $sentStamps) {
            return $envelope;
        }

        /** @var SentStamp $lastStamp */
        $lastStamp = end($sentStamps);
        if (self::class !== $lastStamp->getSenderClass()) {
            return $envelope;
        }

        $key = key($sentStamps);
        if (null !== $key) {
            $sentStamps[$key] = new SentStamp(\get_class($this->decorated), $lastStamp->getSenderAlias());
        }

        return $envelope->withoutAll(SentStamp::class)->with(...array_values($sentStamps));
    }
}
