<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tracing\Cache;

use Symfony\Contracts\Cache\NamespacedPoolInterface;

/**
 * @internal
 */
class TraceableTagAwareCacheAdapterForV3WithNamespace extends TraceableTagAwareCacheAdapterForV3 implements NamespacedPoolInterface
{
    public function withSubNamespace(string $namespace): static
    {
        if (!$this->decoratedAdapter instanceof NamespacedPoolInterface) {
            throw new \BadMethodCallException(\sprintf('The %s::withSubNamespace() method is not supported because the decorated adapter does not implement the "%s" interface.', self::class, NamespacedPoolInterface::class));
        }

        $clone = clone $this;
        $clone->decoratedAdapter = $this->decoratedAdapter->withSubNamespace($namespace);
        $clone->namespace = null === $this->namespace
            ? $namespace
            : \sprintf('%s.%s', $this->namespace, $namespace);

        return $clone;
    }
}
