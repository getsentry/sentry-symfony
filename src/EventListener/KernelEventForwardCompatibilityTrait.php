<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\EventListener;

use Symfony\Component\HttpKernel\Event\KernelEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Provides forward compatibility with newer Symfony versions.
 *
 * @internal
 */
trait KernelEventForwardCompatibilityTrait
{
    protected function isMainRequest(KernelEvent $event): bool
    {
        return method_exists($event, 'isMainRequest')
            ? $event->isMainRequest()
            : HttpKernelInterface::SUB_REQUEST !== $event->getRequestType()
        ;
    }
}
