<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\Tracing\Cache;

use Sentry\SentryBundle\Tracing\Cache\TraceableTagAwareCacheAdapter;
use Sentry\SentryBundle\Tracing\Cache\TraceableTagAwareCacheAdapterForV3WithNamespace;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\Adapter\TraceableTagAwareAdapter;
use Symfony\Component\Cache\Internal\TraceableAdapterCallback;
use Symfony\Component\Cache\Messenger\EarlyExpirationDispatcher;
use Symfony\Component\Cache\Messenger\EarlyExpirationMessage;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ReverseContainer;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\TraceableMessageBus;
use Symfony\Contracts\Cache\NamespacedPoolInterface;

/**
 * @phpstan-extends AbstractTraceableCacheAdapterTest<TraceableTagAwareCacheAdapter, TagAwareAdapterInterface>
 */
final class TraceableTagAwareCacheAdapterTest extends AbstractTraceableCacheAdapterTest
{
    public function testManuallyConfiguredEarlyExpirationKeepsTheOriginalCallback(): void
    {
        if (!class_exists(EarlyExpirationDispatcher::class) || !interface_exists(MessageBusInterface::class) || !class_exists(ReverseContainer::class)) {
            $this->markTestSkipped('This test requires Symfony Cache with Messenger support.');
        }

        $pool = new TagAwareAdapter(new ArrayAdapter());
        $pool->save($pool->getItem('catalog')->set('cached'));
        $loader = static function (): string {
            return 'refreshed';
        };
        $container = new Container();
        $container->set('catalog.pool', $pool);
        $container->set('catalog.loader', $loader);
        $reverse = new ReverseContainer($container, $container);
        $bus = new TraceableMessageBus(new MessageBus());
        $pool->setCallbackWrapper(new EarlyExpirationDispatcher($bus, $reverse));

        $transaction = new Transaction(new TransactionContext(), $this->hub);
        $transaction->initSpanRecorder();
        $this->hub->method('getSpan')->willReturn($transaction);
        $cache = $this->createCacheAdapter($pool);

        $this->assertSame('cached', $cache->get('catalog', $loader, \INF));
        $this->assertSame('cached', $pool->getItem('catalog')->get());
        $messages = $bus->getDispatchedMessages();
        $this->assertCount(1, $messages);
        $message = $messages[0]['message'];
        $this->assertInstanceOf(EarlyExpirationMessage::class, $message);
        $this->assertSame($loader, $message->findCallback($reverse));
        $this->assertSame($pool, $message->findPool($reverse));

        $this->assertSame('cached', $cache->get('catalog', $loader, 0.0));
        $this->assertNotNull($transaction->getSpanRecorder());
        $spans = $transaction->getSpanRecorder()->getSpans();
        $this->assertCount(3, $spans);
        $this->assertArrayNotHasKey('cache.hit', $spans[1]->getData());
        $this->assertTrue($spans[2]->getData()['cache.hit']);
    }

    public function testManuallyWrappedTraceableAdapterWithEarlyExpirationKeepsTheOriginalCallback(): void
    {
        if (
            !class_exists(EarlyExpirationDispatcher::class)
            || !class_exists(TraceableAdapterCallback::class)
            || !method_exists(TraceableTagAwareAdapter::class, 'getPool')
            || !interface_exists(MessageBusInterface::class)
            || !class_exists(ReverseContainer::class)
        ) {
            $this->markTestSkipped('This test requires Symfony Cache with TraceableAdapter early expiration support.');
        }

        $pool = new TagAwareAdapter(new ArrayAdapter());
        $pool->save($pool->getItem('catalog')->set('cached'));
        $symfonyTraceablePool = new TraceableTagAwareAdapter($pool);
        $loader = static function (): string {
            return 'refreshed';
        };
        $container = new Container();
        $container->set('catalog.pool', $symfonyTraceablePool);
        $container->set('catalog.loader', $loader);
        $reverse = new ReverseContainer($container, $container);
        $bus = new TraceableMessageBus(new MessageBus());
        $pool->setCallbackWrapper(new EarlyExpirationDispatcher($bus, $reverse));

        $transaction = new Transaction(new TransactionContext(), $this->hub);
        $transaction->initSpanRecorder();
        $this->hub->method('getSpan')->willReturn($transaction);
        $cache = $this->createCacheAdapter($symfonyTraceablePool);

        $this->assertSame('cached', $cache->get('catalog', $loader, \INF));
        $messages = $bus->getDispatchedMessages();
        $this->assertCount(1, $messages);
        $message = $messages[0]['message'];
        $this->assertInstanceOf(EarlyExpirationMessage::class, $message);
        $this->assertSame($loader, $message->findCallback($reverse));
        $this->assertSame($symfonyTraceablePool, $message->findPool($reverse));
    }

    public function testInvalidateTags(): void
    {
        $transaction = new Transaction(new TransactionContext(), $this->hub);
        $transaction->initSpanRecorder();

        $this->hub->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);

        $decoratedAdapter = $this->createMock(self::getAdapterClassFqcn());
        $decoratedAdapter->expects($this->once())
            ->method('invalidateTags')
            ->with(['foo'])
            ->willReturn(true);

        $adapter = $this->createCacheAdapter($decoratedAdapter);

        $this->assertTrue($adapter->invalidateTags(['foo']));
        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame('cache.invalidate_tags', $spans[1]->getOp());
        $this->assertNotNull($spans[1]->getEndTimestamp());
    }

    public function testWithSubNamespaceThrowsWhenNotNamespaced(): void
    {
        if (!interface_exists(NamespacedPoolInterface::class)) {
            $this->markTestSkipped('Namespaced caches are not supported by this Symfony version.');
        }

        $decoratedAdapter = $this->createMock(TagAwareAdapterInterface::class);
        $adapter = new TraceableTagAwareCacheAdapterForV3WithNamespace($this->hub, $decoratedAdapter);

        $this->expectException(\BadMethodCallException::class);
        $this->expectExceptionMessage('withSubNamespace() method is not supported');

        $adapter->withSubNamespace('foo');
    }

    public function testWithSubNamespaceReturnsNamespacedAdapter(): void
    {
        if (!interface_exists(NamespacedPoolInterface::class)) {
            $this->markTestSkipped('Namespaced caches are not supported by this Symfony version.');
        }

        $decoratedAdapter = new TagAwareAdapter(new ArrayAdapter(), new ArrayAdapter());
        if (!method_exists($decoratedAdapter, 'withSubNamespace')) {
            $this->markTestSkipped('TagAwareAdapter::withSubNamespace() is not available in this Symfony version.');
        }
        $namespacedAdapter = $decoratedAdapter->withSubNamespace('foo');

        $adapter = new TraceableTagAwareCacheAdapterForV3WithNamespace($this->hub, $decoratedAdapter);

        $result = $adapter->withSubNamespace('foo');

        $this->assertInstanceOf(NamespacedPoolInterface::class, $result);
        $this->assertNotSame($adapter, $result);

        $ref = new \ReflectionProperty($result, 'decoratedAdapter');
        if (\PHP_VERSION_ID < 80100) {
            $ref->setAccessible(true);
        }

        $this->assertEquals($namespacedAdapter, $ref->getValue($result));
    }

    public function testNamespaceIsAddedToSpanData(): void
    {
        if (!interface_exists(NamespacedPoolInterface::class)) {
            $this->markTestSkipped('Namespaced caches are not supported by this Symfony version.');
        }

        $transaction = new Transaction(new TransactionContext(), $this->hub);
        $transaction->initSpanRecorder();

        $this->hub->expects($this->any())
            ->method('getSpan')
            ->willReturn($transaction);

        $decoratedAdapter = new TagAwareAdapter(new ArrayAdapter(), new ArrayAdapter());
        if (!method_exists($decoratedAdapter, 'withSubNamespace')) {
            $this->markTestSkipped('TagAwareAdapter::withSubNamespace() is not available in this Symfony version.');
        }
        $adapter = new TraceableTagAwareCacheAdapterForV3WithNamespace($this->hub, $decoratedAdapter);

        $namespaced = $adapter->withSubNamespace('foo')->withSubNamespace('bar');

        $namespaced->delete('example');
        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame('cache.remove', $spans[1]->getOp());
        $this->assertSame('foo.bar', $spans[1]->getData()['cache.namespace']);
    }

    public function testSingleNamespaceIsAddedToSpanData(): void
    {
        if (!interface_exists(NamespacedPoolInterface::class)) {
            $this->markTestSkipped('Namespaced caches are not supported by this Symfony version.');
        }

        $transaction = new Transaction(new TransactionContext(), $this->hub);
        $transaction->initSpanRecorder();

        $this->hub->expects($this->any())
            ->method('getSpan')
            ->willReturn($transaction);

        $decoratedAdapter = new TagAwareAdapter(new ArrayAdapter(), new ArrayAdapter());
        if (!method_exists($decoratedAdapter, 'withSubNamespace')) {
            $this->markTestSkipped('TagAwareAdapter::withSubNamespace() is not available in this Symfony version.');
        }
        $adapter = new TraceableTagAwareCacheAdapterForV3WithNamespace($this->hub, $decoratedAdapter);

        $namespaced = $adapter->withSubNamespace('foo');

        $namespaced->delete('example');
        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame('cache.remove', $spans[1]->getOp());
        $this->assertSame('foo', $spans[1]->getData()['cache.namespace']);
    }

    /**
     * {@inheritdoc}
     */
    protected function createCacheAdapter(AdapterInterface $decoratedAdapter): TraceableTagAwareCacheAdapter
    {
        return new TraceableTagAwareCacheAdapter($this->hub, $decoratedAdapter);
    }

    /**
     * {@inheritdoc}
     */
    protected static function getAdapterClassFqcn(): string
    {
        return TagAwareAdapterInterface::class;
    }
}
