<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\Tracing\Cache;

use Sentry\SentryBundle\Tracing\Cache\TraceableCacheAdapter;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Contracts\Cache\NamespacedPoolInterface;

/**
 * @phpstan-extends AbstractTraceableCacheAdapterTest<TraceableCacheAdapter, AdapterInterface>
 */
final class TraceableCacheAdapterTest extends AbstractTraceableCacheAdapterTest
{
    /**
     * {@inheritdoc}
     */
    protected function createCacheAdapter(AdapterInterface $decoratedAdapter): TraceableCacheAdapter
    {
        return new TraceableCacheAdapter($this->sentry, $decoratedAdapter);
    }

    /**
     * {@inheritdoc}
     */
    protected static function getAdapterClassFqcn(): string
    {
        return AdapterInterface::class;
    }

    public function testPlainAdapterDoesNotAdvertiseNamespaces(): void
    {
        if (!interface_exists(NamespacedPoolInterface::class)) {
            $this->markTestSkipped('Namespaced caches are not supported by this Symfony version.');
        }

        $decoratedAdapter = $this->createMock(static::getAdapterClassFqcn());
        $adapter = $this->createCacheAdapter($decoratedAdapter);

        static::assertNotInstanceOf(NamespacedPoolInterface::class, $adapter);
    }
}
