<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\End2End;

use Sentry\Event;
use Sentry\EventType;
use Sentry\SentryBundle\Tests\End2End\App\KernelWithMessengerTracing;
use Sentry\SentryBundle\Tests\End2End\App\KernelWithMessengerTracingSharedContext;
use Sentry\SentryBundle\Tests\End2End\App\Messenger\FooMessage;
use Sentry\SentryBundle\Tests\End2End\App\Messenger\StaticInMemoryTransport;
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

    public function testWorkerErrorIsInTheTraceOfTheRequestThatDispatchedTheMessage(): void
    {
        $client = static::createClient(['debug' => false]);
        $client->request('GET', '/dispatch-unrecoverable-message');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $this->consumeMessages($client->getKernel(), 1);

        $requestTrace = $this->findEvent(EventType::transaction())->getContexts()['trace'];
        $errorTrace = $this->findEvent(EventType::event())->getContexts()['trace'];

        $this->assertSame($requestTrace['trace_id'], $errorTrace['trace_id']);
        $this->assertSame($requestTrace['span_id'], $errorTrace['parent_span_id']);
    }

    public function testWorkerErrorsKeepTheTraceOfTheirOwnRequestWhenTheContextIsShared(): void
    {
        $client = static::createClient(['debug' => false, 'shared_context' => true]);
        $client->request('GET', '/dispatch-unrecoverable-message');
        $client->request('GET', '/dispatch-unrecoverable-message');

        $this->consumeMessages($client->getKernel(), 2);

        $requestTransactions = $this->findEvents(EventType::transaction());
        $errors = $this->findEvents(EventType::event());
        $this->assertCount(2, $requestTransactions);
        $this->assertCount(2, $errors);

        foreach ($requestTransactions as $index => $requestTransaction) {
            $this->assertSame($requestTransaction->getContexts()['trace']['trace_id'], $errors[$index]->getContexts()['trace']['trace_id']);
        }

        $this->assertNotSame($errors[0]->getContexts()['trace']['trace_id'], $errors[1]->getContexts()['trace']['trace_id']);
    }

    public function testMessageWithoutTraceStartsANewTrace(): void
    {
        $client = static::createClient(['debug' => false]);
        (new StaticInMemoryTransport())->send(new Envelope(new FooMessage(false)));

        $this->consumeMessages($client->getKernel(), 1);

        $errorTrace = $this->findEvent(EventType::event())->getContexts()['trace'];

        $this->assertNotEmpty($errorTrace['trace_id']);
        $this->assertArrayNotHasKey('parent_span_id', $errorTrace);
    }

    private function consumeMessages(KernelInterface $kernel, int $limit): void
    {
        $commandTester = new CommandTester((new Application($kernel))->find('messenger:consume'));
        $commandTester->execute(['receivers' => ['async'], '--limit' => $limit, '--time-limit' => 1]);
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    private function findEvent(EventType $type): Event
    {
        $events = $this->findEvents($type);

        $this->assertCount(1, $events);

        return $events[0];
    }

    /**
     * @return list<Event>
     */
    private function findEvents(EventType $type): array
    {
        return array_values(array_filter(StubTransport::$events, static function (Event $event) use ($type): bool {
            return $type === $event->getType();
        }));
    }
}
