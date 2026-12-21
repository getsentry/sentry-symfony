<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tracing\Messenger;

use Sentry\SentryBundle\Sentry;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;

if (!interface_exists(SendersLocatorInterface::class)) {
    return;
}

/**
 * Decorates Messenger's senders locator to wrap async senders in {@see TraceableSender}.
 *
 * @internal
 */
final class TraceableSendersLocator implements SendersLocatorInterface
{
    /**
     * @var SendersLocatorInterface
     */
    private $decorated;

    /**
     * @var Sentry
     */
    private $sentry;

    /**
     * @var bool
     */
    private $enabled;

    public function __construct(SendersLocatorInterface $decorated, Sentry $sentry, bool $enabled = true)
    {
        $this->decorated = $decorated;
        $this->sentry = $sentry;
        $this->enabled = $enabled;
    }

    /**
     * {@inheritdoc}
     */
    public function getSenders(Envelope $envelope): iterable
    {
        if (!$this->enabled) {
            yield from $this->decorated->getSenders($envelope);

            return;
        }

        foreach ($this->decorated->getSenders($envelope) as $alias => $sender) {
            if ($sender instanceof SyncTransport) {
                yield $alias => $sender;

                continue;
            }

            yield $alias => new TraceableSender($sender, $this->sentry, (string) $alias);
        }
    }
}
