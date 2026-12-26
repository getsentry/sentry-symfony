<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\EventListener;

use Sentry\Logs\Logs;
use Symfony\Component\HttpKernel\Event\TerminateEvent;

/**
 * RequestListener for sentry log related events.
 */
class LogRequestListener
{
    /**
     * Flushes the logs on kernel termination.
     *
     * @return void
     */
    public function handleKernelTerminateEvent(TerminateEvent $event): void
    {
        Logs::getInstance()->flush();
    }
}
