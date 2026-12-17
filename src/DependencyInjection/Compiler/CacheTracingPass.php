<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\DependencyInjection\Compiler;

use Sentry\SentryBundle\Tracing\Cache\TraceableCacheAdapterForV3WithNamespace;
use Sentry\SentryBundle\Tracing\Cache\TraceableTagAwareCacheAdapterForV3WithNamespace;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\Messenger\EarlyExpirationDispatcher;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Cache\NamespacedPoolInterface;

final class CacheTracingPass implements CompilerPassInterface
{
    /**
     * {@inheritdoc}
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->getParameter('sentry.tracing.cache.enabled')) {
            return;
        }

        foreach ($container->findTaggedServiceIds('cache.pool') as $serviceId => $tags) {
            $cachePoolDefinition = $container->getDefinition($serviceId);

            if ($cachePoolDefinition->isAbstract()) {
                continue;
            }

            $definitionClass = $this->resolveDefinitionClass($container, $cachePoolDefinition);

            if (null === $definitionClass) {
                continue;
            }

            $tagAware = is_a($definitionClass, TagAwareAdapterInterface::class, true);
            $templateId = $tagAware
                ? 'sentry.tracing.traceable_tag_aware_cache_adapter'
                : 'sentry.tracing.traceable_cache_adapter';

            if (!$container->hasDefinition($templateId)) {
                continue;
            }

            $innerId = $serviceId . '.traceable.inner';
            $earlyExpiration = $this->prepareEarlyExpiration($cachePoolDefinition, $serviceId, $innerId, $tags);

            // Fail safe: if early expiration (or a custom callback wrapper) is wired in a way
            // we don't recognize (e.g. after a Symfony upgrade), skip instrumenting this pool
            // rather than risking a broken container or runtime crash.
            if (null === $earlyExpiration) {
                continue;
            }

            // This pass runs in TYPE_BEFORE_REMOVING (after ResolveChildDefinitionsPass and
            // DecoratorServicePass), so we instantiate a concrete definition from the template
            // and replace the service in-place instead of using ChildDefinition / setDecoratedService().
            $traceableCachePoolDefinition = clone $container->getDefinition($templateId);
            if (interface_exists(NamespacedPoolInterface::class)) {
                if (is_a($definitionClass, NamespacedPoolInterface::class, true)) {
                    $traceableCachePoolDefinition->setClass($tagAware
                        ? TraceableTagAwareCacheAdapterForV3WithNamespace::class
                        : TraceableCacheAdapterForV3WithNamespace::class);
                } elseif (null !== $cachePoolDefinition->getFactory() && !$cachePoolDefinition->isLazy()) {
                    // A factory can return a more specific pool. Lazy proxies only expose the declared interfaces.
                    $factory = [$traceableCachePoolDefinition->getClass(), 'create'];
                    if (\is_callable($factory)) {
                        $traceableCachePoolDefinition->setFactory($factory);
                    }
                }
            }

            $traceableCachePoolDefinition
                ->setAbstract(false)
                ->replaceArgument(1, new Reference($innerId))
                ->addMethodCall('setEarlyExpiration', [$earlyExpiration])
                ->setPublic($cachePoolDefinition->isPublic())
                ->setShared($cachePoolDefinition->isShared())
                ->setLazy($cachePoolDefinition->isLazy())
                ->setTags($cachePoolDefinition->getTags());

            $cachePoolDefinition->setPublic(false)->setTags([]);

            if ($earlyExpiration) {
                // EarlyExpirationMessage resolves the inner pool instance via ReverseContainer,
                // so container.reversible must stay on the inner service (and container.do_not_inline
                // keeps it from being inlined before RegisterReverseContainerPass runs in TYPE_AFTER_REMOVING).
                // Keeping cache.pool with its original name ensures CacheCollectorPass (debug mode)
                // and CachePoolPrunerPass also target the inner pool under the original pool name.
                $traceableCachePoolDefinition->clearTag('cache.pool')->clearTag('container.reversible');
                $tags[0]['name'] = $tags[0]['name'] ?? $serviceId;
                $cachePoolDefinition
                    ->addTag('cache.pool', $tags[0])
                    ->addTag('container.reversible')
                    ->addTag('container.do_not_inline');
            }

            $container->setDefinition($innerId, $cachePoolDefinition);
            $container->setDefinition($serviceId, $traceableCachePoolDefinition);
        }
    }

    /**
     * Checks whether Symfony's CachePoolPass registered EarlyExpirationDispatcher on the pool
     * and retargets its fallback callback-wrapper factory to the inner pool service ID.
     *
     * CachePoolPass wires early expiration like this:
     *   $pool->setCallbackWrapper(new EarlyExpirationDispatcher(
     *       $messageBus,
     *       $reverseContainer,
     *       $pool->setCallbackWrapper(null) // factory returning the previous wrapper (e.g. LockRegistry::compute)
     *   ));
     *
     * Because $serviceId is replaced with Sentry's wrapper (which does not expose Symfony's
     * public setCallbackWrapper()), that factory must be repointed to $innerId (mirroring
     * Symfony's own CacheCollectorPass).
     *
     * @param array<int, array<string, mixed>> $tags
     *
     * @return bool|null False for regular pools, true when early expiration was safely retargeted,
     *                   or null when early expiration / setCallbackWrapper uses an unrecognized shape
     *                   and the pool should be skipped instead of risking a crash
     */
    private function prepareEarlyExpiration(Definition $definition, string $serviceId, string $innerId, array $tags): ?bool
    {
        $hasEarlyExpirationTag = isset($tags[0]['early_expiration_message_bus']);
        $callbackWrapperCalls = [];

        foreach ($definition->getMethodCalls() as [$method, $args]) {
            if ('setCallbackWrapper' === $method) {
                $callbackWrapperCalls[] = $args;
            }
        }

        if (!$hasEarlyExpirationTag && [] === $callbackWrapperCalls) {
            return false;
        }

        // Only instrument early-expiration pools when Symfony's container wiring matches what
        // we know how to retarget safely; otherwise leave the pool untouched.
        if ([] === $callbackWrapperCalls || !$definition->hasTag('container.reversible')) {
            return null;
        }

        $factoriesToRewrite = [];

        foreach ($callbackWrapperCalls as $args) {
            if (!isset($args[0]) || !$args[0] instanceof Definition || EarlyExpirationDispatcher::class !== $args[0]->getClass()) {
                return null;
            }

            foreach ($args[0]->getArguments() as $argument) {
                if ($argument instanceof Definition && [new Reference($serviceId), 'setCallbackWrapper'] == $argument->getFactory()) {
                    $factoriesToRewrite[] = $argument;
                }
            }
        }

        if ([] === $factoriesToRewrite) {
            return null;
        }

        foreach ($factoriesToRewrite as $factoryDefinition) {
            $factoryDefinition->setFactory([new Reference($innerId), 'setCallbackWrapper']);
        }

        return true;
    }

    private function resolveDefinitionClass(ContainerBuilder $container, Definition $definition): ?string
    {
        $class = $definition->getClass();

        while (null === $class && $definition instanceof ChildDefinition) {
            $definition = $container->findDefinition($definition->getParent());
            $class = $definition->getClass();
        }

        return $class;
    }
}
