<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

if (!interface_exists(StampInterface::class)) {
    return;
}

/**
 * Carries the Sentry trace of the code that dispatched a message to the worker that handles it.
 *
 * Transports store the class name of the stamp with the message, so renaming this class
 * breaks the decoding of messages that are still queued.
 *
 * @internal
 */
final class SentryTraceStamp implements StampInterface
{
    /**
     * @var string
     */
    private $sentryTrace;

    /**
     * @var string
     */
    private $baggage;

    /**
     * @var float|null
     */
    private $publishedAt;

    public function __construct(string $sentryTrace, string $baggage, ?float $publishedAt = null)
    {
        $this->sentryTrace = $sentryTrace;
        $this->baggage = $baggage;
        $this->publishedAt = $publishedAt;
    }

    public function getSentryTrace(): string
    {
        return $this->sentryTrace;
    }

    public function getBaggage(): string
    {
        return $this->baggage;
    }

    /**
     * Returns the Unix timestamp, in seconds, at which the message was sent to the transport.
     */
    public function getPublishedAt(): ?float
    {
        return $this->publishedAt;
    }
}
