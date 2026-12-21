<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\Tracing\Messenger;

use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\SentryBundle\Messenger\SentryTraceStamp;
use Sentry\SentryBundle\Sentry;
use Sentry\SentryBundle\Tracing\Messenger\TracingMiddleware;
use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;

final class TracingMiddlewareTest extends TestCase
{
    /**
     * @var Sentry
     */
    private $sentry;

    /**
     * @var Transaction
     */
    private $transaction;

    protected function setUp(): void
    {
        if (!interface_exists(MessageBusInterface::class)) {
            $this->markTestSkipped('Messenger missing');
        }

        SentrySdk::init(ClientBuilder::create([
            'dsn' => 'https://public@example.invalid/1',
            'default_integrations' => false,
            'traces_sample_rate' => 1.0,
        ])->getClient());

        $this->sentry = new Sentry();
        $this->transaction = $this->sentry->startTransaction(TransactionContext::make()->setName('GET /'));
        $this->sentry->setSpan($this->transaction);
    }

    public function testMessageSentToTransportIsRecordedInAPublishSpanThatTheWorkerContinues(): void
    {
        $sender = $this->createSender(new TransportMessageIdStamp('42'));
        $sent = $this->dispatch(['async' => $sender]);

        $span = $this->getPublishSpan();
        $this->assertSame('queue.publish', $span->getOp());
        $this->assertSame('auto.queue', $span->getOrigin());
        $this->assertSame('stdClass', $span->getDescription());
        $this->assertSame(SpanStatus::ok(), $span->getStatus());
        $this->assertNotNull($span->getEndTimestamp());
        $this->assertSame([
            'messaging.system' => 'symfony',
            'messaging.destination.name' => 'async',
            'messaging.message.id' => '42',
        ], $span->getData());
        $this->assertSame($this->transaction, $this->sentry->getSpan());

        $stamp = $sent->last(SentryTraceStamp::class);
        $this->assertInstanceOf(SentryTraceStamp::class, $stamp);
        $this->assertSame($span->toTraceparent(), $stamp->getSentryTrace());
        $this->assertSame($span->toBaggage(), $stamp->getBaggage());
        $this->assertNotNull($stamp->getPublishedAt());
    }

    public function testPublishSpanNamesTheFirstTransportOfAMessageSentToSeveral(): void
    {
        $this->dispatch([
            'async' => $this->createSender(new TransportMessageIdStamp('async-1')),
            'audit' => $this->createSender(new TransportMessageIdStamp('audit-1')),
        ]);

        // Workers report each transport separately, so the name and the ID must match one of them
        $data = $this->getPublishSpan()->getData();
        $this->assertSame('async', $data['messaging.destination.name']);
        $this->assertSame('async-1', $data['messaging.message.id']);
    }

    public function testPublishSpanSkipsTheSyncTransportWhenNamingTheDestination(): void
    {
        $this->dispatch([
            'sync' => new SyncTransport(new MessageBus()),
            'async' => $this->createSender(new TransportMessageIdStamp('async-1')),
        ]);

        $data = $this->getPublishSpan()->getData();
        $this->assertSame('async', $data['messaging.destination.name']);
        $this->assertSame('async-1', $data['messaging.message.id']);
    }

    public function testPublishSpanOmitsAMessageIdThatCannotBeMatchedToTheFirstTransport(): void
    {
        $this->dispatch([
            'async' => $this->createSender(),
            'audit' => $this->createSender(new TransportMessageIdStamp('audit-1')),
        ]);

        $data = $this->getPublishSpan()->getData();
        $this->assertSame('async', $data['messaging.destination.name']);
        $this->assertArrayNotHasKey('messaging.message.id', $data);
    }

    public function testMessageDispatchedAgainWhileItIsSentFinishesBothPublishSpans(): void
    {
        $redispatch = new class {
            /**
             * @var MessageBusInterface|null
             */
            public $bus;
        };
        $sender = $this->createMock(SenderInterface::class);
        $sender->method('send')->willReturnCallback(static function (Envelope $envelope) use ($redispatch): Envelope {
            $bus = $redispatch->bus;

            // A handler on a sync transport can dispatch the same message object again
            if ($bus instanceof MessageBusInterface) {
                $redispatch->bus = null;
                $bus->dispatch($envelope->getMessage());
            }

            return $envelope;
        });

        $sendersLocator = $this->createSendersLocator(['async' => $sender]);
        $middleware = new TracingMiddleware($this->sentry, true, $sendersLocator);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SendMessageToTransportsEvent::class, [$middleware, 'handleSendMessageToTransportsEvent']);
        $bus = new MessageBus([$middleware, new SendMessageMiddleware($sendersLocator, $dispatcher)]);
        $redispatch->bus = $bus;

        $bus->dispatch(new \stdClass());

        $spans = $this->getRecordedSpans();
        $this->assertCount(3, $spans);
        [, $outerSpan, $innerSpan] = $spans;
        $this->assertSame($outerSpan->getSpanId(), $innerSpan->getParentSpanId());
        $this->assertNotNull($outerSpan->getEndTimestamp());
        $this->assertNotNull($innerSpan->getEndTimestamp());
        $this->assertSame($this->transaction, $this->sentry->getSpan());
    }

    public function testMessageSentOnlyToTheSyncTransportIsNotTraced(): void
    {
        $sent = $this->dispatch(['sync' => new SyncTransport(new MessageBus())]);

        $this->assertNull($sent->last(SentryTraceStamp::class));
        $this->assertSame([$this->transaction], $this->getRecordedSpans());
    }

    public function testFailedSendFinishesThePublishSpanWithAnError(): void
    {
        $sender = $this->createMock(SenderInterface::class);
        $sender->method('send')->willThrowException(new \RuntimeException('Connection refused'));

        try {
            $this->dispatch(['async' => $sender]);
            $this->fail('The exception of the sender must be rethrown.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Connection refused', $exception->getMessage());
        }

        $this->assertSame(SpanStatus::internalError(), $this->getPublishSpan()->getStatus());
        $this->assertSame($this->transaction, $this->sentry->getSpan());
    }

    public function testMessageIsNotTracedWhenTracingIsDisabled(): void
    {
        $sent = $this->dispatch(['async' => $this->createSender()], false);

        $this->assertNull($sent->last(SentryTraceStamp::class));
        $this->assertSame([$this->transaction], $this->getRecordedSpans());
    }

    public function testBusWithoutTheMiddlewareGetsTheTraceButNoPublishSpan(): void
    {
        $middleware = new TracingMiddleware($this->sentry);
        $sendersLocator = $this->createSendersLocator(['async' => $this->createSender()]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SendMessageToTransportsEvent::class, [$middleware, 'handleSendMessageToTransportsEvent']);

        $sent = (new MessageBus([new SendMessageMiddleware($sendersLocator, $dispatcher)]))->dispatch(new \stdClass());

        $stamp = $sent->last(SentryTraceStamp::class);
        $this->assertInstanceOf(SentryTraceStamp::class, $stamp);
        $this->assertSame($this->transaction->toTraceparent(), $stamp->getSentryTrace());
        $this->assertSame([$this->transaction], $this->getRecordedSpans());
    }

    /**
     * @param array<string, SenderInterface> $senders
     */
    private function dispatch(array $senders, bool $enabled = true): Envelope
    {
        $sendersLocator = $this->createSendersLocator($senders);
        $middleware = new TracingMiddleware($this->sentry, $enabled, $sendersLocator);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SendMessageToTransportsEvent::class, [$middleware, 'handleSendMessageToTransportsEvent']);

        return (new MessageBus([$middleware, new SendMessageMiddleware($sendersLocator, $dispatcher)]))->dispatch(new \stdClass());
    }

    /**
     * @param array<string, SenderInterface> $senders
     */
    private function createSendersLocator(array $senders): SendersLocatorInterface
    {
        $sendersLocator = $this->createMock(SendersLocatorInterface::class);
        $sendersLocator->method('getSenders')->willReturnCallback(static function () use ($senders): iterable {
            yield from $senders;
        });

        return $sendersLocator;
    }

    private function createSender(TransportMessageIdStamp ...$stamps): SenderInterface
    {
        $sender = $this->createMock(SenderInterface::class);
        $sender->method('send')->willReturnCallback(static function (Envelope $envelope) use ($stamps): Envelope {
            return $envelope->with(...$stamps);
        });

        return $sender;
    }

    private function getPublishSpan(): Span
    {
        $spans = $this->getRecordedSpans();
        $this->assertCount(2, $spans);

        return $spans[1];
    }

    /**
     * @return Span[]
     */
    private function getRecordedSpans(): array
    {
        $spanRecorder = $this->transaction->getSpanRecorder();
        $this->assertNotNull($spanRecorder);

        return $spanRecorder->getSpans();
    }
}
