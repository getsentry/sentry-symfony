<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\End2End;

use Doctrine\DBAL\Connection;
use Sentry\SentryBundle\Sentry;
use Sentry\SentryBundle\Tests\End2End\App\CacheLoader;
use Sentry\SentryBundle\Tests\End2End\App\KernelWithTracing;
use Sentry\SentryBundle\Tests\End2End\App\Messenger\StaticInMemoryTransport;
use Sentry\SentryBundle\Tracing\Cache\TraceableCacheAdapter;
use Sentry\Tracing\TransactionContext;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Messenger\EarlyExpirationDispatcher;
use Symfony\Component\Cache\Messenger\EarlyExpirationHandler;
use Symfony\Component\Cache\Messenger\EarlyExpirationMessage;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * @runTestsInSeparateProcesses
 */
class TracingCacheEnd2EndTest extends WebTestCase
{
    protected static function getKernelClass(): string
    {
        return KernelWithTracing::class;
    }

    protected function setUp(): void
    {
        StubTransport::$events = [];
    }

    public function testPopulateStringCache(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/tracing/cache/populate-string');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];
        $this->assertCount(2, $event->getSpans());

        $getSpan = $event->getSpans()[0];
        $this->assertEquals('cache.get', $getSpan->getOp());
        $this->assertEquals(14, $getSpan->getData('cache.item_size'));
        $this->assertFalse($getSpan->getData('cache.hit'));

        $putSpan = $event->getSpans()[1];
        $this->assertEquals('cache.put', $putSpan->getOp());
        $this->assertEquals(14, $putSpan->getData('cache.item_size'));
        $this->assertNull($putSpan->getData('cache.hit'));

        // assert that put is a sibling span to get
        $this->assertNotEquals($getSpan->getSpanId(), $putSpan->getParentSpanId());
        $this->assertEquals($getSpan->getParentSpanId(), $putSpan->getParentSpanId());
    }

    public function testCacheHit(): void
    {
        $client = static::createClient(['debug' => false]);

        // Populate the cache by having a cache miss
        $client->request('GET', '/tracing/cache/populate-string');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $client->request('GET', '/tracing/cache/populate-string');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        // The second event is the request that hits the cache
        $this->assertCount(2, StubTransport::$events);

        $event = StubTransport::$events[1];
        $this->assertCount(1, $event->getSpans());

        $span = $event->getSpans()[0];
        $this->assertEquals('cache.get', $span->getOp());
        $this->assertEquals(14, $span->getData('cache.item_size'));
        $this->assertTrue($span->getData('cache.hit'));
    }

    public function testEarlyExpirationRefreshIsDispatchedToMessenger(): void
    {
        if (Kernel::VERSION_ID < 50200 || !class_exists(EarlyExpirationDispatcher::class) || !interface_exists(MessageBusInterface::class)) {
            $this->markTestSkipped('This test requires Symfony 5.2+ Cache with Messenger support.');
        }

        $container = self::bootKernel(['debug' => false])->getContainer();
        $cache = $container->get('test.catalog');
        $loader = $container->get(CacheLoader::class);
        $sentry = $container->get('test.sentry');
        $this->assertInstanceOf(TraceableCacheAdapter::class, $cache);
        $this->assertInstanceOf(CacheInterface::class, $cache);
        $this->assertInstanceOf(CacheLoader::class, $loader);
        $this->assertInstanceOf(Sentry::class, $sentry);
        $cache->get('catalog', static function (): string {
            return 'cached';
        });

        $transaction = $sentry->startTransaction(TransactionContext::make()->setName('catalog'));
        $sentry->setSpan($transaction);
        try {
            // Force early recomputation while the item is still a hit.
            $this->assertSame('cached', $cache->get('catalog', $loader, \INF));
        } finally {
            $sentry->setSpan(null);
            $transaction->finish();
        }

        $this->assertSame(0, $loader->calls);
        $sent = (new StaticInMemoryTransport())->getSent();
        $this->assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        $this->assertInstanceOf(EarlyExpirationMessage::class, $message);
        $spans = StubTransport::$events[0]->getSpans();
        $this->assertCount(2, $spans);
        $this->assertSame('cache.get', $spans[0]->getOp());
        $this->assertSame(6, $spans[0]->getData('cache.item_size'));
        $this->assertNull($spans[0]->getData('cache.hit'));
        $this->assertSame('queue.publish', $spans[1]->getOp());

        $handler = $container->get('test.cache_refresh_handler');
        $this->assertInstanceOf(EarlyExpirationHandler::class, $handler);
        $handler($message);
        $this->assertSame('refreshed', $cache->get('catalog', $loader, 0.0));
        $this->assertSame(1, $loader->calls);
    }

    public function testNonStringItemSize(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/tracing/cache/populate-integer');
        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertCount(1, StubTransport::$events);

        $event = StubTransport::$events[0];
        $this->assertCount(2, $event->getSpans());

        $span = $event->getSpans()[0];
        $this->assertEquals('cache.get', $span->getOp());
        $this->assertNull($span->getData('cache.item_size'));
    }

    public function testDeleteCacheSpan(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/tracing/cache/delete');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];

        $this->assertCount(1, $event->getSpans());

        $span = $event->getSpans()[0];
        $this->assertEquals('cache.remove', $span->getOp());
        $this->assertNull($span->getData('cache.item_size'));
    }

    public function testGetWithDbSpan(): void
    {
        if (!class_exists(Connection::class)) {
            $this->markTestSkipped('Skipped if doctrine is not available');
        }
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/tracing/cache/populate-string-with-db');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];

        $this->assertCount(3, $event->getSpans());
        $getSpan = $event->getSpans()[0];
        $this->assertEquals('cache.get', $getSpan->getOp());

        $dbSpan = $event->getSpans()[1];
        $this->assertEquals('db.sql.query', $dbSpan->getOp());

        $putSpan = $event->getSpans()[2];
        $this->assertEquals('cache.put', $putSpan->getOp());

        // assert that the DB call is a child span of the get operation
        $this->assertEquals($getSpan->getSpanId(), $dbSpan->getParentSpanId());

        // assert that get and put are siblings
        $this->assertEquals($getSpan->getParentSpanId(), $putSpan->getParentSpanId());
    }

    public function testCrashInCallback(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/tracing/cache/crash');
        $this->assertSame(500, $client->getResponse()->getStatusCode());

        $this->assertCount(2, StubTransport::$events);

        // This is the exception from the callback
        $event = StubTransport::$events[0];
        $this->assertCount(1, $event->getExceptions());
        $this->assertSame('crash in callback', $event->getExceptions()[0]->getValue());
        $this->assertCount(0, $event->getSpans());

        $spansEvent = StubTransport::$events[1];
        $this->assertCount(2, $spansEvent->getSpans());

        $getSpan = $spansEvent->getSpans()[0];
        $this->assertEquals('cache.get', $getSpan->getOp());

        // This is the span for rendering the error page (I think)
        $span = $spansEvent->getSpans()[1];
        $this->assertEquals('http.server', $span->getOp());
        $this->assertEquals('auto.http.server', $span->getOrigin());
    }

    public function testPsrCachePopulateString(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/tracing/cache/psr/populate-string');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];

        // PSR caches will only have two spans, one for the get and one for put
        $this->assertCount(2, $event->getSpans());

        $getSpan = $event->getSpans()[0];
        $this->assertEquals('cache.get', $getSpan->getOp());

        $putSpan = $event->getSpans()[1];
        $this->assertEquals('cache.put', $putSpan->getOp());
    }

    public function testPsrCacheHit(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/tracing/cache/psr/populate-string');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        // This populates the cache and is tested in a different test
        $this->assertCount(1, StubTransport::$events);
        $this->assertCount(2, StubTransport::$events[0]->getSpans());

        $client->request('PUT', '/tracing/cache/psr/populate-string');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $this->assertCount(2, StubTransport::$events);
        $event = StubTransport::$events[1];

        $this->assertCount(1, $event->getSpans());
        $span = $event->getSpans()[0];
        $this->assertEquals('cache.get', $span->getOp());
        $this->assertTrue($span->getData('cache.hit'));
    }

    public function testPsrCacheDelete(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/tracing/cache/psr/delete');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];

        $this->assertCount(1, $event->getSpans());
        $span = $event->getSpans()[0];
        $this->assertEquals('cache.remove', $span->getOp());
        $this->assertNull($span->getData('cache.item_size'));
    }

    public function testNamespacedTagAwareCache(): void
    {
        if (!interface_exists(\Symfony\Contracts\Cache\NamespacedPoolInterface::class)) {
            $this->markTestSkipped('Namespaced caches are not supported by this Symfony version.');
        }

        $client = static::createClient(['debug' => false]);
        $cache = static::getContainer()->get('cache.app.taggable');

        // make sure that the configured taggable cache supports namespaces before running this test
        if (!$cache instanceof \Symfony\Contracts\Cache\NamespacedPoolInterface) {
            $this->markTestSkipped('The configured tag-aware cache pool does not support namespaces.');
        }

        $client->request('GET', '/tracing/cache/namespaced/populate');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $this->assertCount(1, StubTransport::$events);
        $event = StubTransport::$events[0];

        $cacheGetSpans = array_values(array_filter($event->getSpans(), static function ($span) {
            return 'cache.get' === $span->getOp();
        }));
        $this->assertNotEmpty($cacheGetSpans);

        $cachePutSpans = array_filter($event->getSpans(), static function ($span) {
            return 'cache.put' === $span->getOp();
        });
        $this->assertNotEmpty($cachePutSpans);
    }
}
