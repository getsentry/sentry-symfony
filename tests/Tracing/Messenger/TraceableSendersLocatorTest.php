<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\Tracing\Messenger;

use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentryBundle\Messenger\SentryTraceStamp;
use Sentry\SentryBundle\Sentry;
use Sentry\SentryBundle\Tests\EventListener\Fixtures\SendDailyReportMessage;
use Sentry\SentryBundle\Tracing\Messenger\TraceableSender;
use Sentry\SentryBundle\Tracing\Messenger\TraceableSendersLocator;
use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\TransactionContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;

final class TraceableSendersLocatorTest extends TestCase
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
        if (!interface_exists(SendersLocatorInterface::class)) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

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

    public function testWrapsAsyncSendersAndLeavesSyncTransportUntouched(): void
    {
        $asyncSender = $this->createMock(SenderInterface::class);
        $syncSender = new SyncTransport($this->createMock(MessageBusInterface::class));

        $innerLocator = $this->createMock(SendersLocatorInterface::class);
        $innerLocator->method('getSenders')->willReturn([
            'async' => $asyncSender,
            'sync' => $syncSender,
        ]);

        $locator = new TraceableSendersLocator($innerLocator, $this->sentry);
        $senders = iterator_to_array($locator->getSenders(new Envelope(new SendDailyReportMessage())));

        $this->assertInstanceOf(TraceableSender::class, $senders['async']);
        $this->assertSame($syncSender, $senders['sync']);
    }

    public function testYieldsUnwrappedSendersWhenDisabled(): void
    {
        $asyncSender = $this->createMock(SenderInterface::class);
        $innerLocator = $this->createMock(SendersLocatorInterface::class);
        $innerLocator->method('getSenders')->willReturn(['async' => $asyncSender]);

        $locator = new TraceableSendersLocator($innerLocator, $this->sentry, false);
        $senders = iterator_to_array($locator->getSenders(new Envelope(new SendDailyReportMessage())));

        $this->assertSame($asyncSender, $senders['async']);
    }

    public function testTraceableSenderRecordsQueuePublishSpanUpdatesTraceStampAndNormalizesSentStamp(): void
    {
        $transaction = $this->sentry->startTransaction(TransactionContext::make()->setName('GET /dispatch'));
        $this->sentry->setSpan($transaction);

        $innerSender = new class($this->sentry) implements SenderInterface {
            /**
             * @var Span|null
             */
            public $activeSpan;

            /**
             * @var Sentry
             */
            private $sentry;

            public function __construct(Sentry $sentry)
            {
                $this->sentry = $sentry;
            }

            public function send(Envelope $envelope): Envelope
            {
                $this->activeSpan = $this->sentry->getSpan();

                return $envelope->with(new TransportMessageIdStamp('pub-99'));
            }
        };

        $sender = new TraceableSender($innerSender, $this->sentry, 'async');
        $envelope = new Envelope(new SendDailyReportMessage(), [
            new SentryTraceStamp('old-trace', 'old-baggage'),
            new SentStamp(TraceableSender::class, 'async'),
        ]);

        $sentEnvelope = $sender->send($envelope);

        $this->assertSame($transaction, $this->sentry->getSpan());
        $this->assertNotNull($innerSender->activeSpan);
        $this->assertNotSame($transaction, $innerSender->activeSpan);

        /** @var SentStamp|null $sentStamp */
        $sentStamp = $sentEnvelope->last(SentStamp::class);
        $this->assertNotNull($sentStamp);
        $this->assertSame(\get_class($innerSender), $sentStamp->getSenderClass());
        $this->assertSame('async', $sentStamp->getSenderAlias());

        /** @var SentryTraceStamp|null $traceStamp */
        $traceStamp = $sentEnvelope->last(SentryTraceStamp::class);
        $this->assertNotNull($traceStamp);

        $transaction->finish();

        $this->assertCount(1, $this->transport->events);
        $spans = $this->transport->events[0]->getSpans();
        $this->assertCount(1, $spans);

        $publishSpan = $spans[0];
        $this->assertSame('queue.publish', $publishSpan->getOp());
        $this->assertSame('auto.queue', $publishSpan->getOrigin());
        $this->assertSame(SendDailyReportMessage::class, $publishSpan->getDescription());
        $this->assertSame(SpanStatus::ok(), $publishSpan->getStatus());
        $this->assertSame('async', $publishSpan->getData()['messaging.destination.name'] ?? null);
        $this->assertSame('pub-99', $publishSpan->getData()['messaging.message.id'] ?? null);
        $this->assertSame($publishSpan->toTraceparent(), $traceStamp->getSentryTrace());
    }

    public function testTraceableSenderIgnoresMessageIdOfPreviousTransport(): void
    {
        $transaction = $this->sentry->startTransaction(TransactionContext::make()->setName('parent transaction'));
        $this->sentry->setSpan($transaction);

        $innerSender = $this->createMock(SenderInterface::class);
        $innerSender->method('send')->willReturnArgument(0);

        $sender = new TraceableSender($innerSender, $this->sentry, 'async');
        $sender->send(new Envelope(new SendDailyReportMessage(), [new TransportMessageIdStamp('previous-transport-id')]));
        $transaction->finish();

        $spans = $this->transport->events[0]->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(['messaging.destination.name' => 'async'], $spans[0]->getData());
    }

    public function testTraceableSenderMarksSpanAsInternalErrorWhenTransportThrows(): void
    {
        $transaction = $this->sentry->startTransaction(TransactionContext::make()->setName('GET /dispatch'));
        $this->sentry->setSpan($transaction);

        $innerSender = $this->createMock(SenderInterface::class);
        $innerSender->method('send')->willThrowException(new \RuntimeException('broker down'));

        $sender = new TraceableSender($innerSender, $this->sentry, 'async');

        try {
            $sender->send(new Envelope(new SendDailyReportMessage()));
            $this->fail('Expected exception was not thrown.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('broker down', $exception->getMessage());
        }

        $this->assertSame($transaction, $this->sentry->getSpan());
        $transaction->finish();

        $spans = $this->transport->events[0]->getSpans();
        $this->assertCount(1, $spans);
        $this->assertSame(SpanStatus::internalError(), $spans[0]->getStatus());
    }

    public function testTraceableSenderSkipsSpanCreationWithoutSampledParentSpan(): void
    {
        $envelope = new Envelope(new SendDailyReportMessage(), [
            new SentryTraceStamp('existing-trace', 'existing-baggage'),
        ]);

        $innerSender = $this->createMock(SenderInterface::class);
        $innerSender->expects($this->once())->method('send')->willReturnArgument(0);

        $sender = new TraceableSender($innerSender, $this->sentry, 'async');
        $sentEnvelope = $sender->send($envelope);

        /** @var SentryTraceStamp|null $traceStamp */
        $traceStamp = $sentEnvelope->last(SentryTraceStamp::class);
        $this->assertNotNull($traceStamp);
        $this->assertSame('existing-trace', $traceStamp->getSentryTrace());
    }
}
