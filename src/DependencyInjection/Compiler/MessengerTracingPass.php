<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\DependencyInjection\Compiler;

use Sentry\SentryBundle\Sentry;
use Sentry\SentryBundle\Tracing\Messenger\TraceableSendersLocator;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * @internal
 */
final class MessengerTracingPass implements CompilerPassInterface
{
    /**
     * {@inheritdoc}
     */
    public function process(ContainerBuilder $container): void
    {
        if (
            !$container->hasParameter('sentry.tracing.enabled')
            || !$container->hasParameter('sentry.tracing.messenger.enabled')
            || !$container->getParameter('sentry.tracing.enabled')
            || !$container->getParameter('sentry.tracing.messenger.enabled')
        ) {
            return;
        }

        if (!$container->hasDefinition('messenger.senders_locator')) {
            return;
        }

        $container->register(TraceableSendersLocator::class, TraceableSendersLocator::class)
            ->setArgument(0, new Reference(TraceableSendersLocator::class . '.inner'))
            ->setArgument(1, new Reference(Sentry::class))
            ->setArgument(2, $container->getParameter('sentry.tracing.enabled'))
            ->setDecoratedService('messenger.senders_locator');
    }
}
