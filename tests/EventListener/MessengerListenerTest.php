<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\EventListener;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\EventType;
use Sentry\SentryBundle\EventListener\MessengerListener;
use Sentry\SentryBundle\Messenger\SentryTraceStamp;
use Sentry\SentryBundle\Sentry;
use Sentry\SentrySdk;
use Sentry\State\GlobalScope;
use Sentry\State\IsolationScope;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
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

    /**
     * @testWith [true]
     *           [false]
     */
    public function testHandledMessageContinuesTheTraceOfTheDispatcherInATransaction(bool $isolateContextByMessage): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $transport = $this->initSdkWithTracing();
        $sentry = new Sentry();
        $globalTraceId = (string) $sentry->getIsolationScope()->getPropagationContext()->getTraceId();
        $listener = new MessengerListener($sentry, true, $isolateContextByMessage, null, true);
        $envelope = Envelope::wrap((object) [], [
            new SentryTraceStamp('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', 'sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-public_key=public,sentry-sample_rate=1', microtime(true) - 2),
            new TransportMessageIdStamp('42'),
            new RedeliveryStamp(1),
        ]);

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'async'));
        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($envelope, 'async'));

        $this->assertNull($sentry->getSpan());
        $this->assertSame($globalTraceId, (string) $sentry->getIsolationScope()->getPropagationContext()->getTraceId());

        $this->assertCount(1, $transport->events);
        $transaction = $transport->events[0];
        $this->assertSame(EventType::transaction(), $transaction->getType());
        $this->assertSame('stdClass', $transaction->getTransaction());

        $traceContext = $transaction->getContexts()['trace'];
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', $traceContext['trace_id']);
        $this->assertSame('566e3688a61d4bc8', $traceContext['parent_span_id']);
        $this->assertSame('queue.process', $traceContext['op']);
        $this->assertSame('auto.queue', $traceContext['origin']);
        $this->assertSame('ok', $traceContext['status']);

        $data = $traceContext['data'];
        $this->assertIsArray($data);
        $this->assertSame('symfony', $data['messaging.system']);
        $this->assertSame('async', $data['messaging.destination.name']);
        $this->assertSame('42', $data['messaging.message.id']);
        $this->assertSame(1, $data['messaging.message.retry.count']);
        // The publish time of a redelivered message includes its earlier attempts and retry delays
        $this->assertArrayNotHasKey('messaging.message.receive.latency', $data);
    }

    public function testReceiveLatencyIsMeasuredFromThePublishTimeOfTheFirstDelivery(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $transport = $this->initSdkWithTracing();
        $listener = new MessengerListener(new Sentry(), true, true, null, true);
        $envelope = Envelope::wrap((object) [], [
            new SentryTraceStamp('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', '', microtime(true) - 2),
        ]);

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'async'));
        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($envelope, 'async'));

        $this->assertCount(1, $transport->events);
        $data = $transport->events[0]->getContexts()['trace']['data'];
        $this->assertIsArray($data);
        $this->assertSame(0, $data['messaging.message.retry.count']);
        $this->assertGreaterThanOrEqual(2000, $data['messaging.message.receive.latency']);
    }

    public function testFailedMessageCapturesTheErrorInsideTheTransaction(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $transport = $this->initSdkWithTracing();
        $listener = new MessengerListener(new Sentry(), true, true, null, true);
        $envelope = Envelope::wrap((object) [], [
            new SentryTraceStamp('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', ''),
        ]);

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'async'));
        $listener->handleWorkerMessageFailedEvent($this->getMessageFailedEvent($envelope, 'async', new \Exception('boom'), false));

        $this->assertCount(2, $transport->events);
        [$error, $transaction] = $transport->events;
        $this->assertSame(EventType::event(), $error->getType());
        $this->assertSame(EventType::transaction(), $transaction->getType());
        $this->assertSame('internal_error', $transaction->getContexts()['trace']['status']);
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', $error->getContexts()['trace']['trace_id']);
        $this->assertSame($transaction->getContexts()['trace']['span_id'], $error->getContexts()['trace']['span_id']);
    }

    /**
     * @testWith [true]
     *           [false]
     */
    public function testBatchedMessagesAcknowledgedOutOfOrderKeepTheirOwnTransactions(bool $isolateContextByMessage): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $transport = $this->initSdkWithTracing();
        $sentry = new Sentry();
        $globalTraceId = (string) $sentry->getIsolationScope()->getPropagationContext()->getTraceId();
        $listener = new MessengerListener($sentry, true, $isolateContextByMessage, null, true);
        $worker = new Worker([], $this->createMock(MessageBusInterface::class));
        $firstEnvelope = Envelope::wrap((object) [], [new SentryTraceStamp('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', '')]);
        $secondEnvelope = Envelope::wrap((object) [], [new SentryTraceStamp('a61d4bc888951642d6f14a19566e3688-a61d4bc8566e3688-1', '')]);

        // A batch handler acknowledges the first message only after the second one was received
        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($firstEnvelope, 'async'));
        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));
        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($secondEnvelope, 'async'));
        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));
        $listener->handleWorkerMessageFailedEvent($this->getMessageFailedEvent($firstEnvelope, 'async', new \Exception('boom'), false));
        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($secondEnvelope, 'async'));

        $this->assertNull($sentry->getSpan());
        $this->assertSame($globalTraceId, (string) $sentry->getIsolationScope()->getPropagationContext()->getTraceId());

        $this->assertCount(3, $transport->events);
        [$error, $firstTransaction, $secondTransaction] = $transport->events;
        $this->assertSame('566e3688a61d4bc888951642d6f14a19', $firstTransaction->getContexts()['trace']['trace_id']);
        $this->assertSame('internal_error', $firstTransaction->getContexts()['trace']['status']);
        $this->assertSame('a61d4bc888951642d6f14a19566e3688', $secondTransaction->getContexts()['trace']['trace_id']);
        $this->assertSame('ok', $secondTransaction->getContexts()['trace']['status']);
        $this->assertSame($firstTransaction->getContexts()['trace']['span_id'], $error->getContexts()['trace']['span_id']);
    }

    public function testSkippedMessageDiscardsTheTransaction(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $transport = $this->initSdkWithTracing();
        $sentry = new Sentry();
        $globalTraceId = (string) $sentry->getIsolationScope()->getPropagationContext()->getTraceId();
        $listener = new MessengerListener($sentry, true, false, null, true);
        $worker = new Worker([], $this->createMock(MessageBusInterface::class));
        $event = new WorkerMessageReceivedEvent(Envelope::wrap((object) [], [
            new SentryTraceStamp('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', ''),
        ]), 'async');

        $listener->handleWorkerMessageReceivedEvent($event);
        $transaction = $sentry->getSpan();
        $this->assertNotNull($transaction);

        $event->shouldHandle(false);
        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));

        // Finished, so the profiler releases it, but unsampled, so it is not sent
        $this->assertNotNull($transaction->getEndTimestamp());
        $this->assertFalse($transaction->getSampled());
        $this->assertNull($sentry->getSpan());
        $this->assertSame($globalTraceId, (string) $sentry->getIsolationScope()->getPropagationContext()->getTraceId());
        $this->assertSame([], $transport->events);
    }

    /**
     * @return TransportInterface&object{events: list<Event>}
     */
    private function initSdkWithTracing(): TransportInterface
    {
        $transport = new class implements TransportInterface {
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

        SentrySdk::init(ClientBuilder::create([
            'dsn' => 'https://public@example.invalid/1',
            'default_integrations' => false,
            'traces_sample_rate' => 1.0,
        ])->setTransport($transport)->getClient());

        return $transport;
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
