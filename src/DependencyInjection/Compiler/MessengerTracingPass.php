<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\DependencyInjection\Compiler;

use Sentry\SentryBundle\Tracing\Messenger\TracingMiddleware;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Adds the tracing middleware before the `send_message` middleware of every bus,
 * so users don't have to add it to each bus themselves.
 *
 * It must run before the MessengerPass of Symfony, which turns the middleware
 * list of each bus into the bus service arguments.
 */
final class MessengerTracingPass implements CompilerPassInterface
{
    private const SEND_MESSAGE_MIDDLEWARE_IDS = ['send_message', 'messenger.middleware.send_message'];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(TracingMiddleware::class)) {
            return;
        }

        foreach (array_keys($container->findTaggedServiceIds('messenger.bus')) as $busId) {
            $parameter = $busId . '.middleware';

            if (!$container->hasParameter($parameter)) {
                continue;
            }

            $middlewareCollection = $container->getParameter($parameter);

            if (!\is_array($middlewareCollection)) {
                continue;
            }

            foreach ($middlewareCollection as $position => $middleware) {
                if (\is_array($middleware) && \in_array($middleware['id'] ?? null, self::SEND_MESSAGE_MIDDLEWARE_IDS, true)) {
                    array_splice($middlewareCollection, (int) $position, 0, [['id' => TracingMiddleware::class]]);
                    $container->setParameter($parameter, $middlewareCollection);

                    break;
                }
            }
        }
    }
}
