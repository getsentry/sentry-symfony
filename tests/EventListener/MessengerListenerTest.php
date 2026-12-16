<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\EventListener;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\SentryBundle\EventListener\MessengerListener;
use Sentry\SentrySdk;
use Sentry\State\HubAdapter;
use Sentry\State\HubInterface;
use Sentry\State\Scope;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Worker;

final class MessengerListenerTest extends TestCase
{
    /**
     * @var MockObject&ClientInterface
     */
    private $client;

    /**
     * @var MockObject&HubInterface
     */
    private $hub;

    protected function setUp(): void
    {
        $this->client = $this->createMock(ClientInterface::class);
        $this->hub = $this->createMock(HubInterface::class);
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

        $scope = new Scope();

        $this->hub->expects($this->once())
            ->method('withScope')
            ->willReturnCallback(static function (callable $callback) use ($scope): void {
                $callback($scope);
            });

        $this->hub->expects($this->exactly(\count($exceptions)))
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

        $this->hub->expects($this->once())
            ->method('getClient')
            ->willReturn($this->client);

        $this->client->expects($this->once())
            ->method('flush');

        $listener = new MessengerListener($this->hub);
        $listener->handleWorkerMessageFailedEvent($event);

        $sentryEvent = $scope->applyToEvent(Event::createEvent());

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
            $this->hub->expects($this->once())
                ->method('withScope')
                ->willReturnCallback(static function (callable $callback): void {
                    $callback(new Scope());
                });

            $this->hub->expects($this->once())
                ->method('captureEvent')
                ->with(
                    $this->isInstanceOf(Event::class),
                    $this->isInstanceOf(EventHint::class)
                );

            $this->hub->expects($this->once())
                ->method('getClient')
                ->willReturn($this->client);

            $this->client->expects($this->once())
                ->method('flush');
        } else {
            $this->hub->expects($this->never())
                ->method('withScope');

            $this->hub->expects($this->never())
                ->method('captureEvent');
            $this->hub->expects($this->never())
                ->method('getClient');
            $this->client->expects($this->never())
                ->method('flush');
        }

        $listener = new MessengerListener($this->hub, $captureSoftFails);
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

        $this->hub->expects($this->once())
            ->method('getClient')
            ->willReturn($this->client);

        $this->client->expects($this->once())
            ->method('flush');

        $listener = new MessengerListener($this->hub);
        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent(Envelope::wrap((object) []), 'receiver'));
    }

    public function testIsolateBreadcrumbsByMessagePushAndPopScopeWhenEnabled(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        // Received event should push
        $this->hub->expects($this->once())
            ->method('pushScope');

        // Handled event should pop
        $this->hub->expects($this->once())
            ->method('popScope');

        $this->hub->expects($this->once())
            ->method('getClient')
            ->willReturn($this->client);

        $this->client->expects($this->once())
            ->method('flush');

        $listener = new MessengerListener($this->hub, true, true);

        $envelope = Envelope::wrap((object) []);
        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));
        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($envelope, 'receiver'));
    }

    public function testIsolateBreadcrumbsByMessageDoesNotPushOrPopWhenDisabled(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $this->hub->expects($this->never())
            ->method('pushScope');

        $this->hub->expects($this->never())
            ->method('popScope');

        $this->hub->expects($this->once())
            ->method('getClient')
            ->willReturn($this->client);

        $this->client->expects($this->once())
            ->method('flush');

        $listener = new MessengerListener($this->hub, true, false);

        $envelope = Envelope::wrap((object) []);
        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));
        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($envelope, 'receiver'));
    }

    public function testIsolateBreadcrumbsByMessagePopsAfterFailureWhenEnabled(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $this->hub->expects($this->once())
            ->method('pushScope');

        $this->hub->expects($this->once())
            ->method('popScope');

        $this->hub->expects($this->once())
            ->method('withScope')
            ->willReturnCallback(static function (callable $callback): void {
                $callback(new Scope());
            });

        $this->hub->expects($this->once())
            ->method('getClient')
            ->willReturn($this->client);

        $this->client->expects($this->once())
            ->method('flush');

        $listener = new MessengerListener($this->hub, true, true);
        $envelope = Envelope::wrap((object) []);

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));

        $event = $this->getMessageFailedEvent($envelope, 'receiver', new \Exception('boom'), false);
        $listener->handleWorkerMessageFailedEvent($event);
    }

    public function testSkippedMessagePopsScopeOnceWithoutFlushingClient(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $this->hub->expects($this->once())->method('pushScope');
        $this->hub->expects($this->once())->method('popScope');
        $this->hub->expects($this->never())->method('getClient');

        $listener = new MessengerListener($this->hub, true, true);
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
        $globalHub = SentrySdk::getCurrentHub();
        $listener = new MessengerListener($this->hub, true, false, false);
        $envelope = Envelope::wrap((object) []);

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));

        $this->assertSame($globalHub, SentrySdk::getCurrentHub());
    }

    public function testRuntimeContextIsStartedAndEndedForHandledMessage(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        $globalHub = SentrySdk::getCurrentHub();
        $listener = new MessengerListener(HubAdapter::getInstance(), true, false, true);
        $envelope = Envelope::wrap((object) []);

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));

        $this->assertNotSame($globalHub, SentrySdk::getCurrentHub());

        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($envelope, 'receiver'));

        $this->assertSame($globalHub, SentrySdk::getCurrentHub());
    }

    public function testRuntimeContextIsEndedForSkippedMessage(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        $globalHub = SentrySdk::getCurrentHub();
        $listener = new MessengerListener(HubAdapter::getInstance(), true, false, true);
        $worker = new Worker([], $this->createMock(MessageBusInterface::class));
        $event = new WorkerMessageReceivedEvent(Envelope::wrap((object) []), 'receiver');

        $listener->handleWorkerMessageReceivedEvent($event);
        $this->assertNotSame($globalHub, SentrySdk::getCurrentHub());

        $event->shouldHandle(false);
        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));

        $this->assertSame($globalHub, SentrySdk::getCurrentHub());
    }

    public function testSkippedMessagePreservesAnExistingRuntimeContext(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        SentrySdk::startContext();
        $outerHub = SentrySdk::getCurrentHub();
        $listener = new MessengerListener($this->hub, true, true, true);
        $worker = new Worker([], $this->createMock(MessageBusInterface::class));
        $event = new WorkerMessageReceivedEvent(Envelope::wrap((object) []), 'receiver');

        $this->hub->expects($this->once())->method('pushScope');
        $this->hub->expects($this->once())->method('popScope');
        $listener->handleWorkerMessageReceivedEvent($event);
        $event->shouldHandle(false);
        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));

        $this->assertSame($outerHub, SentrySdk::getCurrentHub());
    }

    public function testHandledMessagePreservesAnExistingRuntimeContext(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        SentrySdk::startContext();
        $outerHub = SentrySdk::getCurrentHub();
        $listener = new MessengerListener($this->hub, true, true, true);
        $envelope = Envelope::wrap((object) []);

        $this->hub->expects($this->once())->method('pushScope');
        $this->hub->expects($this->once())->method('popScope');

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));
        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($envelope, 'receiver'));

        $this->assertSame($outerHub, SentrySdk::getCurrentHub());
    }

    public function testFailedMessagePreservesAnExistingRuntimeContext(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        SentrySdk::startContext();
        $outerHub = SentrySdk::getCurrentHub();
        $listener = new MessengerListener($this->hub, false, true, true);
        $envelope = Envelope::wrap((object) []);

        $this->hub->expects($this->once())->method('pushScope');
        $this->hub->expects($this->once())->method('popScope');

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));
        $listener->handleWorkerMessageFailedEvent($this->getMessageFailedEvent($envelope, 'receiver', new \Exception('retrying'), true));

        $this->assertSame($outerHub, SentrySdk::getCurrentHub());
    }

    public function testWorkerRunningDoesNotEndRuntimeContextBeforeAcknowledgement(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        $listener = new MessengerListener(HubAdapter::getInstance(), true, false, true);
        $worker = new Worker([], $this->createMock(MessageBusInterface::class));
        $envelope = Envelope::wrap((object) []);
        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));
        $messageHub = SentrySdk::getCurrentHub();

        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));

        $this->assertSame($messageHub, SentrySdk::getCurrentHub());
        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($envelope, 'receiver'));
        $this->assertNotSame($messageHub, SentrySdk::getCurrentHub());
    }

    public function testBatchHandlerRuntimeContextSurvivesSkippedMessageAndEndsOnAcknowledgement(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        $globalHub = SentrySdk::getCurrentHub();
        $listener = new MessengerListener(HubAdapter::getInstance(), true, false, true);
        $worker = new Worker([], $this->createMock(MessageBusInterface::class));
        $batchEnvelope = Envelope::wrap((object) []);
        $skippedEvent = new WorkerMessageReceivedEvent(Envelope::wrap((object) []), 'receiver');

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($batchEnvelope, 'receiver'));
        $batchHub = SentrySdk::getCurrentHub();
        $this->assertNotSame($globalHub, $batchHub);

        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));
        $this->assertSame($batchHub, SentrySdk::getCurrentHub());

        $listener->handleWorkerMessageReceivedEvent($skippedEvent);
        $skippedEvent->shouldHandle(false);
        $listener->handleWorkerRunningEvent(new WorkerRunningEvent($worker, false));
        $this->assertSame($batchHub, SentrySdk::getCurrentHub());

        $listener->handleWorkerMessageHandledEvent(new WorkerMessageHandledEvent($batchEnvelope, 'receiver'));
        $this->assertSame($globalHub, SentrySdk::getCurrentHub());
    }

    public function testRuntimeContextIsEndedForFailedMessageEvenIfSoftFailIsSkipped(): void
    {
        if (!$this->supportsMessenger()) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        SentrySdk::init();
        $globalHub = SentrySdk::getCurrentHub();
        $listener = new MessengerListener(HubAdapter::getInstance(), false, false, true);
        $envelope = Envelope::wrap((object) []);

        $listener->handleWorkerMessageReceivedEvent(new WorkerMessageReceivedEvent($envelope, 'receiver'));

        $this->assertNotSame($globalHub, SentrySdk::getCurrentHub());

        $event = $this->getMessageFailedEvent($envelope, 'receiver', new \Exception('retrying'), true);
        $listener->handleWorkerMessageFailedEvent($event);

        $this->assertSame($globalHub, SentrySdk::getCurrentHub());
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
