<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\End2End;

use Sentry\Event;
use Sentry\EventType;
use Sentry\SentryBundle\Tests\End2End\App\KernelWithMessengerTracing;
use Sentry\SentryBundle\Tests\End2End\App\KernelWithMessengerTracingSharedContext;
use Sentry\SentryBundle\Tests\End2End\App\Messenger\StaticInMemoryTransport;
use Sentry\SentryBundle\Tests\End2End\App\Messenger\SucceedingMessage;
use Sentry\Tracing\Span;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @runTestsInSeparateProcesses
 */
final class MessengerTracingEnd2EndTest extends WebTestCase
{
    protected static function getKernelClass(): string
    {
        return KernelWithMessengerTracing::class;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        if (true === ($options['shared_context'] ?? false)) {
            return new KernelWithMessengerTracingSharedContext('test', false);
        }

        return parent::createKernel($options);
    }

    protected function setUp(): void
    {
        if (!interface_exists(MessageBusInterface::class)) {
            $this->markTestSkipped('Messenger missing');
        }

        parent::setUp();

        StubTransport::$events = [];
    }

    public function testWorkerContinuesTheTraceOfThePublishSpanOfTheRequest(): void
    {
        $client = static::createClient(['debug' => false]);
        $client->request('GET', '/dispatch-unrecoverable-message');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $this->consumeMessages($client->getKernel(), 1);

        $requestTransaction = $this->findEvent(EventType::transaction(), 'http.server');
        $messageTransaction = $this->findEvent(EventType::transaction(), 'queue.process');
        $error = $this->findEvent(EventType::event(), null);

        $requestTrace = $requestTransaction->getContexts()['trace'];
        $messageTrace = $messageTransaction->getContexts()['trace'];
        $errorTrace = $error->getContexts()['trace'];

        $publishSpans = array_values(array_filter($requestTransaction->getSpans(), static function (Span $span): bool {
            return 'queue.publish' === $span->getOp();
        }));
        $this->assertCount(1, $publishSpans);
        $this->assertSame('async', $publishSpans[0]->getData()['messaging.destination.name'] ?? null);

        $this->assertSame($requestTrace['trace_id'], $messageTrace['trace_id']);
        $this->assertSame((string) $publishSpans[0]->getSpanId(), $messageTrace['parent_span_id']);
        $this->assertSame('internal_error', $messageTrace['status']);
        $this->assertIsArray($messageTrace['data']);
        $this->assertSame('async', $messageTrace['data']['messaging.destination.name']);
        $this->assertSame($messageTrace['trace_id'], $errorTrace['trace_id']);
        $this->assertSame($messageTrace['span_id'], $errorTrace['span_id']);
    }

    public function testHandledMessageFinishesItsTransactionInTheTraceOfTheRequest(): void
    {
        $client = static::createClient(['debug' => false]);
        $client->request('GET', '/dispatch-succeeding-message');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $this->consumeMessages($client->getKernel(), 1);

        $requestTransaction = $this->findEvent(EventType::transaction(), 'http.server');
        $messageTrace = $this->findEvent(EventType::transaction(), 'queue.process')->getContexts()['trace'];

        $this->assertSame($requestTransaction->getContexts()['trace']['trace_id'], $messageTrace['trace_id']);
        $this->assertSame((string) $this->getPublishSpan($requestTransaction)->getSpanId(), $messageTrace['parent_span_id']);
        $this->assertSame('ok', $messageTrace['status']);
        $this->assertSame([], $this->findEvents(EventType::event(), null));
    }

    public function testMessagesKeepTheTraceOfTheirOwnRequestWhenTheContextIsShared(): void
    {
        $client = static::createClient(['debug' => false, 'shared_context' => true]);
        $client->request('GET', '/dispatch-succeeding-message');
        $client->request('GET', '/dispatch-succeeding-message');

        $this->consumeMessages($client->getKernel(), 2);

        $requestTransactions = $this->findEvents(EventType::transaction(), 'http.server');
        $messageTransactions = $this->findEvents(EventType::transaction(), 'queue.process');
        $this->assertCount(2, $requestTransactions);
        $this->assertCount(2, $messageTransactions);

        foreach ($requestTransactions as $index => $requestTransaction) {
            $messageTrace = $messageTransactions[$index]->getContexts()['trace'];

            $this->assertSame($requestTransaction->getContexts()['trace']['trace_id'], $messageTrace['trace_id']);
            $this->assertSame((string) $this->getPublishSpan($requestTransaction)->getSpanId(), $messageTrace['parent_span_id']);
            $this->assertSame('ok', $messageTrace['status']);
        }

        $this->assertNotSame($requestTransactions[0]->getContexts()['trace']['trace_id'], $requestTransactions[1]->getContexts()['trace']['trace_id']);
    }

    public function testMessageWithoutTraceStartsANewTrace(): void
    {
        $client = static::createClient(['debug' => false]);
        (new StaticInMemoryTransport())->send(new Envelope(new SucceedingMessage()));

        $this->consumeMessages($client->getKernel(), 1);

        $messageTrace = $this->findEvent(EventType::transaction(), 'queue.process')->getContexts()['trace'];

        $this->assertNotEmpty($messageTrace['trace_id']);
        $this->assertNull($messageTrace['parent_span_id'] ?? null);
        $this->assertSame('ok', $messageTrace['status']);
    }

    private function consumeMessages(KernelInterface $kernel, int $limit): void
    {
        $commandTester = new CommandTester((new Application($kernel))->find('messenger:consume'));
        $commandTester->execute(['receivers' => ['async'], '--limit' => $limit, '--time-limit' => 1]);
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    private function getPublishSpan(Event $transaction): Span
    {
        $publishSpans = array_values(array_filter($transaction->getSpans(), static function (Span $span): bool {
            return 'queue.publish' === $span->getOp();
        }));

        $this->assertCount(1, $publishSpans);

        return $publishSpans[0];
    }

    private function findEvent(EventType $type, ?string $op): Event
    {
        $events = $this->findEvents($type, $op);

        $this->assertCount(1, $events);

        return $events[0];
    }

    /**
     * @return list<Event>
     */
    private function findEvents(EventType $type, ?string $op): array
    {
        return array_values(array_filter(StubTransport::$events, static function (Event $event) use ($type, $op): bool {
            return $type === $event->getType() && (null === $op || $op === ($event->getContexts()['trace']['op'] ?? null));
        }));
    }
}
