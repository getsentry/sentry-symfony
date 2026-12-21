<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tracing\Messenger;

use Sentry\SentryBundle\Messenger\SentryTraceStamp;
use Sentry\SentryBundle\Sentry;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;

/**
 * Adds the active trace to each message that is sent to a transport, so the worker
 * that handles it continues the trace.
 *
 * @internal
 */
final class TraceStampListener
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

    public function __construct(Sentry $sentry, bool $enabled = true, ?SendersLocatorInterface $sendersLocator = null)
    {
        $this->sentry = $sentry;
        $this->enabled = $enabled;
        $this->sendersLocator = $sendersLocator;
    }

    /**
     * Messenger dispatches this event right before it sends a message to its transports.
     */
    public function handleSendMessageToTransportsEvent(SendMessageToTransportsEvent $event): void
    {
        if (!$this->enabled || !$this->isSentToQueue($event)) {
            return;
        }

        $sentryTrace = $this->sentry->getTraceparent();

        if ('' === $sentryTrace) {
            return;
        }

        $event->setEnvelope(
            $event->getEnvelope()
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
}
