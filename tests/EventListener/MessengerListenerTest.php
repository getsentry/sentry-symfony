<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\EventListener;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\SentryBundle\EventListener\MessengerListener;
use Sentry\SentryBundle\Messenger\SentryTraceStamp;
use Sentry\SentryBundle\Sentry;
use Sentry\SentrySdk;
use Sentry\State\GlobalScope;
use Sentry\State\IsolationScope;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\TransactionContext;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;
use Symfony\Component\Messenger\Worker;

final class MessengerListenerTest extends TestCase
{
    /**
     * @var MockObject&ClientInterface
     */
    private $client;

    /**
     * @var MockObject&Sentry
     */
    private $sentry;

    protected function setUp(): void
    {
        $this->client = $this->createMock(ClientInterface::class);
        $this->sentry = $this->createMock(Sentry::class);
    }

    protected function tearDown(): void
    {
        SentrySdk::endContext();
    }

    /**
     * @dataProvider handleWorkerMessageFailedEventDataProvider
     *
     * @param \Throwable[]          $exceptions
     * @param array<string, string> $expectedTags
     */
    public function testHandleWorkerMessageFailedEvent(array $exceptions, WorkerMessageFailedEvent $event, array $expectedTags, bool $expectedIsHandled): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $scope = new IsolationScope();

        $this->sentry->expects($this->once())
            ->method('withIsolationScope')
            ->willReturnCallback(static function (callable $callback) use ($scope): void {
                $callback($scope);
            });

        $this->sentry->expects($this->exactly(\count($exceptions)))
            ->method('captureEvent')
            ->withConsecutive(...array_map(function (\Throwable $expectedException) use ($expectedIsHandled): array {
                return [
                    $this->anything(),
                    $this->logicalAnd(
                        $this->isInstanceOf(EventHint::class),
                        $this->callback(static function (EventHint $subject) use ($expectedException, $expectedIsHandled) {
                            self::assertSame($expectedException, $subject->exception);
                            self::assertNotNull($subject->mechanism);
                            self::assertSame($expectedIsHandled, $subject->mechanism->isHandled());

                            return true;
                        })
                    ),
                ];
            }, $exceptions));

        $this->sentry->expects($this->once())
            ->method('getClient')
            ->willReturn($this->client);

        $this->client->expects($this->once())
            ->method('flush');

        $listener = new MessengerListener($this->sentry, true, false);
        $listener->handleWorkerMessageFailedEvent($event);

        $sentryEvent = (new GlobalScope())->merge($scope)->applyToEvent(Event::createEvent());

        $this->assertNotNull($sentryEvent);
        $this->assertSame($expectedTags, $sentryEvent->getTags());
    }

    /**
     * @return \Generator<mixed>
     */
    public function handleWorkerMessageFailedEventDataProvider(): \Generator
    {
        if (!$this->supportsMessenger()) {
            return;
        }

        $envelope = Envelope::wrap((object) []);
        $exceptions = [
            new \Exception(),
            new \Exception(),
        ];

        yield 'envelope.throwable INSTANCEOF HandlerFailedException' => [
            $exceptions,
            $this->getMessageFailedEvent($envelope, 'receiver', new HandlerFailedException($envelope, $exceptions), false),
            [
                'messenger.receiver_name' => 'receiver',
                'messenger.message_class' => \get_class($envelope->getMessage()),
            ],
            false,
        ];

        yield 'envelope.throwable INSTANCEOF DelayedMessageHandlingException' => [
            $exceptions,
            $this->getMessageFailedEvent($envelope, 'receiver', new DelayedMessageHandlingException($exceptions), false),
            [
                'messenger.receiver_name' => 'receiver',
                'messenger.message_class' => \get_class($envelope->getMessage()),
            ],
            false,
        ];

        yield 'envelope.throwable INSTANCEOF HandlerFailedException - RETRYING' => [
            $exceptions,
            $this->getMessageFailedEvent($envelope, 'receiver', new HandlerFailedException($envelope, $exceptions), true),
            [
                'messenger.receiver_name' => 'receiver',
                'messenger.message_class' => \get_class($envelope->getMessage()),
            ],
            true,
        ];

        yield 'envelope.throwable INSTANCEOF Exception' => [
            [$exceptions[0]],
            $this->getMessageFailedEvent($envelope, 'receiver', $exceptions[0], false),
            [
                'messenger.receiver_name' => 'receiver',
                'messenger.message_class' => \get_class($envelope->getMessage()),
            ],
            false,
        ];

        yield 'envelope.throwable INSTANCEOF Exception - RETRYING' => [
            [$exceptions[0]],
            $this->getMessageFailedEvent($envelope, 'receiver', $exceptions[0], true),
            [
                'messenger.receiver_name' => 'receiver',
                'messenger.message_class' => \get_class($envelope->getMessage()),
            ],
            true,
        ];

        $envelope = new Envelope((object) [], [new BusNameStamp('bus.foo')]);

        yield 'envelope.stamps CONTAINS BusNameStamp' => [
            [$exceptions[0]],
            $this->getMessageFailedEvent($envelope, 'receiver', $exceptions[0], false),
            [
                'messenger.receiver_name' => 'receiver',
                'messenger.message_class' => \get_class($envelope->getMessage()),
                'messenger.message_bus' => 'bus.foo',
            ],
            false,
        ];
    }

    /**
     * @dataProvider handleWorkerMessageFailedEventWithCaptureSoftFailsFlagDataProvider
     */
    public function testHandleWorkerMessageFailedEventWithCaptureSoftFailsFlag(bool $captureSoftFails, bool $retry, bool $shouldCapture): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $envelope = Envelope::wrap((object) []);
        $event = $this->getMessageFailedEvent($envelope, 'receiver', new \Exception(), $retry);

        if ($shouldCapture) {
            $this->sentry->expects($this->once())
                ->method('withIsolationScope')
                ->willReturnCallback(static function (callable $callback): void {
                    $callback(new IsolationScope());
                });

            $this->sentry->expects($this->once())
                ->method('captureEvent')
                ->with(
                    $this->isInstanceOf(Event::class),
                    $this->isInstanceOf(EventHint::class)
                );

            $this->sentry->expects($this->once())
                ->method('getClient')
                ->willReturn($this->client);

            $this->client->expects($this->once())
                ->method('flush');
        } else {
            $this->sentry->expects($this->never())
                ->method('withIsolationScope');

            $this->sentry->expects($this->never())
                ->method('captureEvent');
            $this->sentry->expects($this->never())
                ->method('getClient');
            $this->client->expects($this->never())
                ->method('flush');
        }

        $listener = new MessengerListener($this->sentry, $captureSoftFails, false);
        $listener->handleWorkerMessageFailedEvent($event);
    }

    /**
     * @return \Generator<mixed>
     */
    public function handleWorkerMessageFailedEventWithCaptureSoftFailsFlagDataProvider(): \Generator
    {
        yield '$captureSoftFails = FALSE && $willRetry = TRUE => KO' => [
            false,
            true,
            false,
        ];

        yield '$captureSoftFails = FALSE && $willRetry = FALSE => OK' => [
            false,
            false,
            true,
        ];

        yield '$captureSoftFails = TRUE && $willRetry = TRUE => OK' => [
            true,
            true,
            true,
        ];

        yield '$captureSoftFails = TRUE && $willRetry = FALSE => OK' => [
            true,
            false,
            true,
        ];
    }

    public function testHandleWorkerMessageHandledEvent(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $this->sentry->expects($this->once())
            ->method('getClient')
            ->willReturn($this->client);

        $this->client->expects($this->once())
            ->method('flush');

        $listener = new MessengerListener($this->sentry, true, false);
        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent(Envelope::wrap((object) []), 'receiver'));
    }

    public function testDoesNotPushOrPopScopeWhenContextIsolationIsDisabled(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $this->sentry->expects($this->never())
            ->method('pushIsolationScope');

        $this->sentry->expects($this->never())
            ->method('popIsolationScope');

        $this->sentry->expects($this->once())
            ->method('getClient')
            ->willReturn($this->client);

        $this->client->expects($this->once())
            ->method('flush');

        $listener = new MessengerListener($this->sentry, true, false);

        $envelope = Envelope::wrap((object) []);
        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));
        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($envelope, 'receiver'));
    }

    public function testSkippedMessagePopsScopeOnceWithoutFlushingClient(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        SentrySdk::startContext();

        $this->sentry->expects($this->once())->method('pushIsolationScope');
        $this->sentry->expects($this->once())->method('popIsolationScope');
        $this->sentry->expects($this->never())->method('getClient');

        $listener = new MessengerListener($this->sentry);
        $worker = new Worker([], $this->createMock(MessageBusInterface::class));
        $event = new WorkerMessageReceivedEvent(Envelope::wrap((object) []), 'receiver');

        $listener->handleWorkerMessageReceivedEvent($event);
        $event->shouldHandle(false);
        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));
        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));
    }

    public function testRuntimeContextIsNotStartedWhenIsolationIsDisabled(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        $globalContext = SentrySdk::getCurrentRuntimeContext();
        $listener = new MessengerListener($this->sentry, true, false);
        $envelope = Envelope::wrap((object) []);

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));

        $this->assertSame($globalContext, SentrySdk::getCurrentRuntimeContext());
    }

    public function testRuntimeContextIsStartedAndEndedForHandledMessage(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        $globalContext = SentrySdk::getCurrentRuntimeContext();
        $listener = new MessengerListener(new Sentry());
        $envelope = Envelope::wrap((object) []);

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));

        $this->assertNotSame($globalContext, SentrySdk::getCurrentRuntimeContext());

        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($envelope, 'receiver'));

        $this->assertSame($globalContext, SentrySdk::getCurrentRuntimeContext());
    }

    public function testRuntimeContextIsEndedForSkippedMessage(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        $globalContext = SentrySdk::getCurrentRuntimeContext();
        $listener = new MessengerListener(new Sentry());
        $worker = new Worker([], $this->createMock(MessageBusInterface::class));
        $event = new WorkerMessageReceivedEvent(Envelope::wrap((object) []), 'receiver');

        $listener->handleWorkerMessageReceivedEvent($event);
        $this->assertNotSame($globalContext, SentrySdk::getCurrentRuntimeContext());

        $event->shouldHandle(false);
        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));

        $this->assertSame($globalContext, SentrySdk::getCurrentRuntimeContext());
    }

    public function testSkippedMessagePreservesAnExistingRuntimeContext(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        SentrySdk::startContext();
        $outerContext = SentrySdk::getCurrentRuntimeContext();
        $outerScope = SentrySdk::getIsolationScope();
        $listener = new MessengerListener(new Sentry());
        $worker = new Worker([], $this->createMock(MessageBusInterface::class));
        $event = new WorkerMessageReceivedEvent(Envelope::wrap((object) []), 'receiver');

        $listener->handleWorkerMessageReceivedEvent($event);
        SentrySdk::getIsolationScope()->setUser(['id' => 'skipped']);
        $event->shouldHandle(false);
        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));

        $this->assertSame($outerContext, SentrySdk::getCurrentRuntimeContext());
        $this->assertSame($outerScope, SentrySdk::getIsolationScope());
        $this->assertNull($outerScope->getUser());
    }

    public function testHandledMessagePreservesAnExistingRuntimeContext(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        SentrySdk::startContext();
        $outerContext = SentrySdk::getCurrentRuntimeContext();
        $listener = new MessengerListener($this->sentry, true, true);
        $envelope = Envelope::wrap((object) []);

        $this->sentry->expects($this->once())->method('pushIsolationScope');
        $this->sentry->expects($this->once())->method('popIsolationScope');

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));
        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($envelope, 'receiver'));

        $this->assertSame($outerContext, SentrySdk::getCurrentRuntimeContext());
    }

    public function testFailedMessagePreservesAnExistingRuntimeContext(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        SentrySdk::startContext();
        $outerContext = SentrySdk::getCurrentRuntimeContext();
        $listener = new MessengerListener($this->sentry, false, true);
        $envelope = Envelope::wrap((object) []);

        $this->sentry->expects($this->once())->method('pushIsolationScope');
        $this->sentry->expects($this->once())->method('popIsolationScope');

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));
        $listener->handleWorkerMessageFailedEvent($this->getMessageFailedEvent($envelope, 'receiver', new \Exception('retrying'), true));

        $this->assertSame($outerContext, SentrySdk::getCurrentRuntimeContext());
    }

    public function testWorkerRunningDoesNotEndRuntimeContextBeforeAcknowledgement(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        $listener = new MessengerListener(new Sentry());
        $worker = new Worker([], $this->createMock(MessageBusInterface::class));
        $envelope = Envelope::wrap((object) []);
        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));
        $messageContext = SentrySdk::getCurrentRuntimeContext();

        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));

        $this->assertSame($messageContext, SentrySdk::getCurrentRuntimeContext());
        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($envelope, 'receiver'));
        $this->assertNotSame($messageContext, SentrySdk::getCurrentRuntimeContext());
    }

    public function testBatchHandlerRuntimeContextSurvivesSkippedMessageAndEndsOnAcknowledgement(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        $globalContext = SentrySdk::getCurrentRuntimeContext();
        $listener = new MessengerListener(new Sentry());
        $worker = new Worker([], $this->createMock(MessageBusInterface::class));
        $batchEnvelope = Envelope::wrap((object) []);
        $skippedEvent = new WorkerMessageReceivedEvent(Envelope::wrap((object) []), 'receiver');

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($batchEnvelope, 'receiver'));
        $batchContext = SentrySdk::getCurrentRuntimeContext();
        $this->assertNotSame($globalContext, $batchContext);

        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));
        $this->assertSame($batchContext, SentrySdk::getCurrentRuntimeContext());

        $listener->handleWorkerMessageReceivedEvent($skippedEvent);
        $skippedEvent->shouldHandle(false);
        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));
        $this->assertSame($batchContext, SentrySdk::getCurrentRuntimeContext());

        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($batchEnvelope, 'receiver'));
        $this->assertSame($globalContext, SentrySdk::getCurrentRuntimeContext());
    }

    public function testRuntimeContextIsEndedForFailedMessageEvenIfSoftFailIsSkipped(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        $globalContext = SentrySdk::getCurrentRuntimeContext();
        $listener = new MessengerListener(new Sentry(), false);
        $envelope = Envelope::wrap((object) []);

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));

        $this->assertNotSame($globalContext, SentrySdk::getCurrentRuntimeContext());

        $event = $this->getMessageFailedEvent($envelope, 'receiver', new \Exception('retrying'), true);
        $listener->handleWorkerMessageFailedEvent($event);

        $this->assertSame($globalContext, SentrySdk::getCurrentRuntimeContext());
    }

    public function testSendMessageToTransportsAttachesSentryTraceStampForAsyncSender(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $this->sentry->expects($this->once())
            ->method('getTraceparent')
            ->willReturn('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1');

        $this->sentry->expects($this->once())
            ->method('getBaggage')
            ->willReturn('sentry-trace_id=566e3688a61d4bc888951642d6f14a19');

        $asyncSender = $this->createMock(SenderInterface::class);

        $listener = new MessengerListener($this->sentry);
        $envelope = new Envelope((object) [], [new SentryTraceStamp('stale-trace', 'stale-baggage')]);
        $event = $this->createSendMessageToTransportsEvent($envelope, ['async' => $asyncSender]);

        $listener->handleSendMessageToTransportsEvent($event);

        $stamps = $event->getEnvelope()->all(SentryTraceStamp::class);
        $this->assertCount(1, $stamps);
        $this->assertInstanceOf(SentryTraceStamp::class, $stamps[0]);
        $this->assertSame('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', $stamps[0]->getSentryTrace());
        $this->assertSame('sentry-trace_id=566e3688a61d4bc888951642d6f14a19', $stamps[0]->getBaggage());
    }

    public function testSendMessageToTransportsSkipsSyncOnlySenders(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        if (!method_exists(SendMessageToTransportsEvent::class, 'getSenders')) {
            $this->markTestSkipped('SendMessageToTransportsEvent::getSenders() requires Symfony 6.2+.');
        }

        $this->sentry->expects($this->never())->method('getTraceparent');
        $this->sentry->expects($this->never())->method('getBaggage');

        $syncSender = new SyncTransport($this->createMock(MessageBusInterface::class));

        $listener = new MessengerListener($this->sentry);
        $envelope = Envelope::wrap((object) []);
        $event = $this->createSendMessageToTransportsEvent($envelope, ['sync' => $syncSender]);

        $listener->handleSendMessageToTransportsEvent($event);

        $this->assertSame([], $event->getEnvelope()->all(SentryTraceStamp::class));
    }

    public function testSendMessageToTransportsSkipsWhenPropagationHeadersAreEmpty(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $this->sentry->expects($this->once())->method('getTraceparent')->willReturn('');
        $this->sentry->expects($this->once())->method('getBaggage')->willReturn('');

        $asyncSender = $this->createMock(SenderInterface::class);

        $listener = new MessengerListener($this->sentry);
        $envelope = Envelope::wrap((object) []);
        $event = $this->createSendMessageToTransportsEvent($envelope, ['async' => $asyncSender]);

        $listener->handleSendMessageToTransportsEvent($event);

        $this->assertSame([], $event->getEnvelope()->all(SentryTraceStamp::class));
    }

    public function testReceivedMessageContinuesTraceFromStampInIsolatedContext(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        $sentry = new Sentry();
        $listener = new MessengerListener($sentry);
        $envelope = new Envelope((object) [], [
            new SentryTraceStamp(
                '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
                'sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-public_key=public,sentry-sample_rate=1'
            ),
        ]);

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));

        $propagationContext = SentrySdk::getIsolationScope()->getPropagationContext();
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', (string) $propagationContext->getTraceId());
        $this->assertSame('566e3688a61d4bc8', (string) $propagationContext->getParentSpanId());
        $this->assertTrue($propagationContext->getParentSampled());

        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($envelope, 'receiver'));
    }

    public function testReceivedMessageInExistingRuntimeContextClearsInheritedSpanAndRestoresOuterTrace(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        \Sentry\init(['traces_sample_rate' => 1.0]);
        SentrySdk::startContext();
        $sentry = new Sentry();

        $outerTransaction = $sentry->startTransaction(TransactionContext::make()->setName('outer'));
        $outerChildSpan = $outerTransaction->startChild(SpanContext::make()->setOp('outer.child'));
        $sentry->setSpan($outerChildSpan);
        $outerTraceId = (string) $outerTransaction->getTraceId();

        $listener = new MessengerListener($sentry);
        $stampedEnvelope = new Envelope((object) [], [
            new SentryTraceStamp(
                '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
                'sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-public_key=public'
            ),
        ]);

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($stampedEnvelope, 'receiver'));

        $this->assertNull($sentry->getSpan());
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', $sentry->getIsolationScope()->getTraceContext()['trace_id']);

        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($stampedEnvelope, 'receiver'));

        $this->assertSame($outerChildSpan, $sentry->getSpan());
        $this->assertSame($outerTraceId, $sentry->getIsolationScope()->getTraceContext()['trace_id']);

        // An unstamped message in an existing context gets a fresh trace instead of inheriting the outer one
        $unstampedEnvelope = Envelope::wrap((object) []);
        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($unstampedEnvelope, 'receiver'));

        $this->assertNull($sentry->getSpan());
        $this->assertNotSame($outerTraceId, $sentry->getIsolationScope()->getTraceContext()['trace_id']);

        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($unstampedEnvelope, 'receiver'));

        $this->assertSame($outerChildSpan, $sentry->getSpan());
    }

    public function testReceivedMessageWithoutContextIsolationContinuesTraceAndResetsOnUnstampedMessage(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        $sentry = new Sentry();
        $listener = new MessengerListener($sentry, true, false);

        $stampedEnvelope = new Envelope((object) [], [
            new SentryTraceStamp(
                '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
                'sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-public_key=public'
            ),
        ]);

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($stampedEnvelope, 'receiver'));
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', (string) $sentry->getIsolationScope()->getPropagationContext()->getTraceId());
        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($stampedEnvelope, 'receiver'));

        $unstampedEnvelope = Envelope::wrap((object) []);
        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($unstampedEnvelope, 'receiver'));
        $this->assertNotSame('566e3688a61d4bc888951642d6f14a19', (string) $sentry->getIsolationScope()->getPropagationContext()->getTraceId());
        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($unstampedEnvelope, 'receiver'));
    }

    /**
     * @param array<string, SenderInterface> $senders
     */
    private function createSendMessageToTransportsEvent(Envelope $envelope, array $senders): SendMessageToTransportsEvent
    {
        $constructor = (new \ReflectionClass(SendMessageToTransportsEvent::class))->getConstructor();

        if (null !== $constructor && $constructor->getNumberOfParameters() >= 2) {
            return new SendMessageToTransportsEvent($envelope, $senders);
        }

        /** @phpstan-ignore arguments.count (Symfony < 6.2 compatibility) */
        return new SendMessageToTransportsEvent($envelope);
    }

    private function getMessageFailedEvent(Envelope $envelope, string $receiverName, \Throwable $error, bool $retry): WorkerMessageFailedEvent
    {
        $event = new WorkerMessageFailedEvent($envelope, $receiverName, $error);

        if ($retry) {
            $event->setForRetry();
        }

        return $event;
    }

    private function supportsMessenger(): bool
    {
        return interface_exists(MessageBusInterface::class);
    }
}
