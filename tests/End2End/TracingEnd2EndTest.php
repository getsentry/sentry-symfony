<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\End2End;

use Sentry\Event;
use Sentry\EventType;
use Sentry\SentryBundle\Tests\End2End\App\KernelWithTracing;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @runTestsInSeparateProcesses
 */
class TracingEnd2EndTest extends WebTestCase
{
    protected static function getKernelClass(): string
    {
        return KernelWithTracing::class;
    }

    protected function setUp(): void
    {
        parent::setUp();

        StubTransport::$events = [];
    }

    public function testTracingWithDoctrineConnectionPing(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/tracing/ping-database');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertEquals('Success', $response->getContent());
        $this->assertSame(200, $response->getStatusCode());

        $this->assertCount(1, StubTransport::$events, 'Wrong number of events captured');
        $this->assertTracingEventCount(1);
    }

    public function testTracingWithIgnoredTransaction(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/tracing/ignored-transaction');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertEquals('Success', $response->getContent());
        $this->assertSame(200, $response->getStatusCode());

        $this->assertCount(0, StubTransport::$events, 'Ignored transaction should not be sent');
        $this->assertTracingEventCount(0);
    }

    public function testSubRequestWithoutRouteDoesNotFinishTheTransaction(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/tracing/sub-request-without-route');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatusCode());

        $transactions = array_values(array_filter(StubTransport::$events, static function (Event $event): bool {
            return 'GET tracing_sub_request_without_route' === $event->getTransaction();
        }));

        $this->assertCount(1, $transactions);

        $spanOps = array_map(static function ($span): ?string {
            return $span->getOp();
        }, $transactions[0]->getSpans());

        // The span was started after the sub-request, the transaction must still be open then
        $this->assertContains('after.sub_request', $spanOps);
    }

    public function testMessengerPropagatesHttpTransactionTraceToConsumedMessage(): void
    {
        if (!interface_exists(MessageBusInterface::class)) {
            $this->markTestSkipped('Messenger missing');
        }

        $client = static::createClient(['debug' => false]);
        $client->request('GET', '/dispatch-unrecoverable-message');

        $response = $client->getResponse();
        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatusCode());

        $application = new Application($client->getKernel());
        $commandTester = new CommandTester($application->find('messenger:consume'));
        $commandTester->execute([
            'receivers' => ['async'],
            '--limit' => 1,
            '--time-limit' => 1,
        ]);

        $this->assertSame(0, $commandTester->getStatusCode());

        $transactions = array_values(array_filter(StubTransport::$events, static function (Event $event): bool {
            return EventType::transaction() === $event->getType();
        }));
        $errorEvents = array_values(array_filter(StubTransport::$events, static function (Event $event): bool {
            return [] !== $event->getExceptions();
        }));

        $this->assertCount(2, $transactions);
        $this->assertCount(1, $errorEvents);

        $httpTransaction = $transactions[0];
        $queueTransaction = $transactions[1];

        $httpTraceContext = $httpTransaction->getContexts()['trace'];
        $queueTraceContext = $queueTransaction->getContexts()['trace'];
        $errorTraceContext = $errorEvents[0]->getContexts()['trace'];

        $this->assertSame('http.server', $httpTraceContext['op']);
        $publishSpans = array_values(array_filter($httpTransaction->getSpans(), static function ($span): bool {
            return 'queue.publish' === $span->getOp();
        }));
        $this->assertCount(1, $publishSpans);
        $this->assertSame('async', $publishSpans[0]->getData()['messaging.destination.name'] ?? null);

        $this->assertSame('queue.process', $queueTraceContext['op']);
        $this->assertSame('internal_error', $queueTraceContext['status']);
        $queueTraceData = $queueTraceContext['data'] ?? null;
        $this->assertIsArray($queueTraceData);
        $this->assertSame('async', $queueTraceData['messaging.destination.name'] ?? null);
        $this->assertSame($httpTraceContext['trace_id'], $queueTraceContext['trace_id']);
        $this->assertSame((string) $publishSpans[0]->getSpanId(), $queueTraceContext['parent_span_id'] ?? null);
        $this->assertSame($httpTraceContext['trace_id'], $errorTraceContext['trace_id']);
        $this->assertSame($queueTraceContext['span_id'], $errorTraceContext['span_id']);
    }

    private function assertTracingEventCount(int $expectedCount): void
    {
        $tracingEvents = array_values(array_filter(StubTransport::$events, static function (Event $event): bool {
            return EventType::transaction() === $event->getType();
        }));

        $this->assertCount($expectedCount, $tracingEvents, 'Wrong number of tracing events captured');
    }
}
