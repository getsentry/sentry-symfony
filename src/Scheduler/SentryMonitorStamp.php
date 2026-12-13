<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Scheduler;

use Symfony\Component\Messenger\Stamp\StampInterface;

if (!interface_exists(StampInterface::class)) {
    return;
}

/**
 * Sets the full Sentry monitor slug for a scheduled message, without a schedule prefix.
 * Use a stable slug unique to this job, such as "daily-sales-report".
 * The listener normalizes the slug and uses the first 50 characters. If the result
 * is empty or entirely numeric, it falls back to the generated slug.
 * For redispatched messages, put the stamp on the envelope inside RedispatchMessage.
 */
final class SentryMonitorStamp implements StampInterface
{
    /**
     * @var string
     */
    private $slug;

    /**
     * @phpstan-param non-empty-lowercase-string $slug
     *
     * @psalm-param non-empty-string $slug
     */
    public function __construct(string $slug)
    {
        // Symfony hashes the serialized message for its ID. Normalizing here could make two jobs identical.
        $this->slug = $slug;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }
}
