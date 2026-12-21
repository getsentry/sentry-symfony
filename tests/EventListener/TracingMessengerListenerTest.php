<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\EventListener;

use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\EventType;
use Sentry\SentryBundle\EventListener\MessengerListener;
use Sentry\SentryBundle\EventListener\TracingMessengerListener;
use Sentry\SentryBundle\Messenger\SentryTraceStamp;
use Sentry\SentryBundle\Sentry;
use Sentry\SentrySdk;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\TransactionContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SerializedMessageStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Worker;

final class TracingMessengerListenerTest extends TestCase
{
    /**
     * @var object{events: list<Event>}&TransportInterface
     */
    private $transport;

    /**
     * @var Sentry
     */
    private $sentry;

    protected function setUp(): void
    {
        $this->transport = new class implements TransportInterface {
            /**
             * @var list<Event>
             */
            public $events = [];

            public function send(Event $event): Result
            {
                $this->events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        $client = ClientBuilder::create([
            'dsn' => 'https://public@example.invalid/1',
            'default_integrations' => false,
            'traces_sample_rate' => 1.0,
        ])->setTransport($this->transport)->getClient();

        SentrySdk::init($client);
        $this->sentry = new Sentry();
    }

    protected function tearDown(): void
    {
        SentrySdk::endContext();
    }

    public function testHandledMessageStartsAndFinishesQueueProcessTransaction(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $messengerListener = new MessengerListener($this->sentry);
        $tracingListener = new TracingMessengerListener($this->sentry);

        $stamps = [
            new SentryTraceStamp(
                '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
                'sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-public_key=public,sentry-sample_rate=1'
            ),
            new TransportMessageIdStamp('msg-42'),
            new RedeliveryStamp(2),
        ];

        if (class_exists(SerializedMessageStamp::class)) {
            $stamps[] = new SerializedMessageStamp('{"id":42}');
        }

        $message = new Fixtures\SendDailyReportMessage();
        $envelope = new Envelope($message, $stamps);

        $receivedEvent = new WorkerMessageReceivedEvent($envelope, 'async');
        $messengerListener->handleWorkerMessageReceivedEvent($receivedEvent);
        $tracingListener->handleWorkerMessageReceivedEvent($receivedEvent);

        $activeTransaction = $this->sentry->getTransaction();
        $this->assertNotNull($activeTransaction);

        $handledEvent = new WorkerMessageHandledEvent($envelope, 'async');
        $tracingListener->handleWorkerMessageHandledEvent($handledEvent);
        $this->assertNull($this->sentry->getSpan());
        $messengerListener->handleWorkerMessageHandledEvent($handledEvent);

        $this->assertCount(1, $this->transport->events);
        $event = $this->transport->events[0];
        $this->assertSame(EventType::transaction(), $event->getType());
        $this->assertSame(Fixtures\SendDailyReportMessage::class, $event->getTransaction());

        $traceContext = $event->getContexts()['trace'];
        $this->assertSame('queue.process', $traceContext['op']);
        $this->assertSame('auto.queue', $traceContext['origin']);
        $this->assertSame('ok', $traceContext['status']);
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', $traceContext['trace_id']);
        $this->assertSame('566e3688a61d4bc8', $traceContext['parent_span_id']);

        $traceData = $traceContext['data'] ?? null;
        $this->assertIsArray($traceData);

        $expectedData = [
            'messaging.destination.name' => 'async',
            'messaging.message.retry.count' => 2,
            'messaging.message.id' => 'msg-42',
        ];
        if (class_exists(SerializedMessageStamp::class)) {
            $expectedData['messaging.message.body.size'] = 9;
        }

        foreach ($expectedData as $key => $value) {
            $this->assertSame($value, $traceData[$key] ?? null);
        }
    }

    public function testFailedMessageLinksCapturedErrorToQueueProcessTransactionAndRestoresScope(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $messengerListener = new MessengerListener($this->sentry, true, false);
        $tracingListener = new TracingMessengerListener($this->sentry);

        $envelope = new Envelope(new Fixtures\SendDailyReportMessage());
        $receivedEvent = new WorkerMessageReceivedEvent($envelope, 'async');
        $messengerListener->handleWorkerMessageReceivedEvent($receivedEvent);
        $tracingListener->handleWorkerMessageReceivedEvent($receivedEvent);

        $failedEvent = new WorkerMessageFailedEvent($envelope, 'async', new \RuntimeException('boom'));
        $tracingListener->handleWorkerMessageFailedEvent($failedEvent);
        $messengerListener->handleWorkerMessageFailedEvent($failedEvent);
        $tracingListener->cleanupFailedMessageSpan($failedEvent);

        $this->assertNull($this->sentry->getSpan());
        $this->assertCount(2, $this->transport->events);

        $transactionEvent = $this->transport->events[0];
        $errorEvent = $this->transport->events[1];

        $this->assertSame(EventType::transaction(), $transactionEvent->getType());
        $this->assertSame((string) SpanStatus::internalError(), $transactionEvent->getContexts()['trace']['status']);
        $this->assertSame(
            $transactionEvent->getContexts()['trace']['trace_id'],
            $errorEvent->getContexts()['trace']['trace_id']
        );
        $this->assertSame(
            $transactionEvent->getContexts()['trace']['span_id'],
            $errorEvent->getContexts()['trace']['span_id']
        );
    }

    public function testCreatesChildSpanWhenParentSpanIsAlreadyActive(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $parentTransaction = $this->sentry->startTransaction(TransactionContext::make()->setName('messenger:consume'));
        $this->sentry->setSpan($parentTransaction);

        $tracingListener = new TracingMessengerListener($this->sentry);
        $envelope = new Envelope(new Fixtures\SendDailyReportMessage());

        $tracingListener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'async'));
        $childSpan = $this->sentry->getSpan();
        $this->assertNotNull($childSpan);
        $this->assertNotSame($parentTransaction, $childSpan);

        $tracingListener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($envelope, 'async'));
        $this->assertSame($parentTransaction, $this->sentry->getSpan());

        $parentTransaction->finish();
        $this->assertCount(1, $this->transport->events);
        $spans = $this->transport->events[0]->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame('queue.process', $spans[0]->getOp());
        $this->assertSame(Fixtures\SendDailyReportMessage::class, $spans[0]->getDescription());
    }

    public function testSkippedMessageDropsSpanWithoutSendingTransaction(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $tracingListener = new TracingMessengerListener($this->sentry);
        $worker = new Worker([], $this->createMock(MessageBusInterface::class));
        $receivedEvent = new WorkerMessageReceivedEvent(new Envelope(new Fixtures\SendDailyReportMessage()), 'async');

        $tracingListener->handleWorkerMessageReceivedEvent($receivedEvent);
        $this->assertNotNull($this->sentry->getSpan());

        $receivedEvent->shouldHandle(false);
        $tracingListener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));

        $this->assertNull($this->sentry->getSpan());
        $this->assertSame([], $this->transport->events);
    }

    public function testLargeBatchSendsTransactionForEveryMessage(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $messengerListener = new MessengerListener($this->sentry);
        $tracingListener = new TracingMessengerListener($this->sentry);
        $envelopes = [];

        for ($i = 0; $i < 150; ++$i) {
            $envelopes[] = $envelope = new Envelope(new Fixtures\SendDailyReportMessage());
            $event = new WorkerMessageReceivedEvent($envelope, 'async');
            $messengerListener->handleWorkerMessageReceivedEvent($event);
            $tracingListener->handleWorkerMessageReceivedEvent($event);
        }

        foreach ($envelopes as $envelope) {
            $event = new WorkerMessageHandledEvent($envelope, 'async');
            $tracingListener->handleWorkerMessageHandledEvent($event);
            $messengerListener->handleWorkerMessageHandledEvent($event);
        }

        $this->assertCount(150, $this->transport->events);
    }

    public function testFinishesTransactionWhenMiddlewareReplacesTheMessage(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $tracingListener = new TracingMessengerListener($this->sentry);

        $tracingListener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent(new Envelope(new Fixtures\SendDailyReportMessage()), 'async'));
        $tracingListener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent(new Envelope(new Fixtures\SendDailyReportMessage()), 'async'));

        $failedEvent = new WorkerMessageFailedEvent(new Envelope(new Fixtures\SendDailyReportMessage()), 'async', new \RuntimeException('failed'));
        $tracingListener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent(new Envelope(new Fixtures\SendDailyReportMessage()), 'async'));
        $tracingListener->handleWorkerMessageFailedEvent($failedEvent);
        $tracingListener->cleanupFailedMessageSpan($failedEvent);

        $this->assertCount(2, $this->transport->events);
        $this->assertNull($this->sentry->getSpan());
    }

    public function testDisabledListenerDoesNotStartTransaction(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $tracingListener = new TracingMessengerListener($this->sentry, false);
        $tracingListener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent(new Envelope(new Fixtures\SendDailyReportMessage()), 'async'));

        $this->assertNull($this->sentry->getSpan());
    }

    private function supportsMessenger(): bool
    {
        return interface_exists(MessageBusInterface::class);
    }
}
