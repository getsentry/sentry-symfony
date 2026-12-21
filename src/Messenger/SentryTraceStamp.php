<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

if (!interface_exists(StampInterface::class)) {
    return;
}

/**
 * Carries Sentry trace propagation headers across Messenger transports.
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

    public function __construct(string $sentryTrace = '', string $baggage = '')
    {
        $this->sentryTrace = $sentryTrace;
        $this->baggage = $baggage;
    }

    public function getSentryTrace(): string
    {
        return $this->sentryTrace;
    }

    public function getBaggage(): string
    {
        return $this->baggage;
    }
}
