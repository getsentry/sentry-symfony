<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\EventListener;

use Composer\InstalledVersions;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Sentry\CheckInStatus;
use Sentry\ClientBuilder;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\MonitorConfig;
use Sentry\Options;
use Sentry\SentryBundle\EventListener\MessengerListener;
use Sentry\SentryBundle\EventListener\SchedulerListener;
use Sentry\SentryBundle\Scheduler\MonitorConfigStamp;
use Sentry\SentryBundle\Scheduler\SentryMonitorStamp;
use Sentry\SentryBundle\Tests\EventListener\Fixtures\SendDailyReportMessage;
use Sentry\SentrySdk;
use Sentry\State\HubAdapter;
use Sentry\State\HubInterface;
use Sentry\State\Scope;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\SerializerStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\EventListener\DispatchSchedulerEventListener;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\Messenger\SchedulerTransport;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Component\Scheduler\Trigger\AbstractDecoratedTrigger;
use Symfony\Component\Scheduler\Trigger\CallbackMessageProvider;
use Symfony\Component\Scheduler\Trigger\CallbackTrigger;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;
use Symfony\Component\Scheduler\Trigger\ExcludeTimeTrigger;
use Symfony\Component\Scheduler\Trigger\JitterTrigger;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Symfony\Component\Scheduler\Trigger\StaticMessageProvider;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

final class SchedulerListenerTest extends TestCase
{
    /**
     * @var MockObject&HubInterface
     */
    private $hub;

    /**
     * @var MockObject&LoggerInterface
     */
    private $logger;

    /**
     * @var list<array{slug: string, status: CheckInStatus, duration: mixed, monitor_config: MonitorConfig|null, check_in_id: string|null}>
     */
    private $checkIns = [];

    /**
     * @var SchedulerListener|null
     */
    private $listener;

    /**
     * @var EventDispatcher
     */
    private $dispatcher;

    /**
     * @var Schedule
     */
    private $schedule;

    /**
     * @var ScheduleProviderInterface|null
     */
    private $scheduleProvider;

    protected function setUp(): void
    {
        if (!class_exists(PreRunEvent::class)) {
            $this->markTestSkipped('This test requires the "symfony/scheduler" Composer package (6.4 or newer) to be installed.');
        }

        $this->checkIns = [];
        $this->logger = $this->createMock(LoggerInterface::class);

        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options(['logger' => $this->logger]));

        $this->hub = $this->createMock(HubInterface::class);
        $this->hub->method('getClient')->willReturn($client);
        $this->hub->method('captureCheckIn')
            ->willReturnCallback(function (string $slug, CheckInStatus $status, $duration = null, ?MonitorConfig $monitorConfig = null, ?string $checkInId = null): string {
                $this->checkIns[] = [
                    'slug' => $slug,
                    'status' => $status,
                    'duration' => $duration,
                    'monitor_config' => $monitorConfig,
                    'check_in_id' => $checkInId,
                ];

                return $checkInId ?? 'check-in-id-' . \count($this->checkIns);
            });

        $this->schedule = new Schedule();
        $this->scheduleProvider = null;
        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addSubscriber(new DispatchSchedulerEventListener(new ServiceLocator([
            'default' => function (): ScheduleProviderInterface { return $this->scheduleProvider ?? $this->schedule; },
            'reports' => function (): ScheduleProviderInterface { return $this->scheduleProvider ?? $this->schedule; },
        ]), $this->dispatcher));
        $this->setListener(new SchedulerListener($this->hub, null, ['app:excluded', '/^default-cleanup/']));
    }

    public function testSuccessfulRun(): void
    {
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new SendDailyReportMessage(), 'Europe/Vienna'));

        $this->assertTrue($this->consume($this->getScheduledEnvelope()));
        $this->assertCount(2, $this->checkIns);

        [$start, $finish] = $this->checkIns;

        $this->assertSame('default-send-daily-report-message', $start['slug']);
        $this->assertSame(CheckInStatus::inProgress(), $start['status']);
        $this->assertNull($start['duration']);
        $this->assertNull($start['check_in_id']);
        $this->assertNotNull($start['monitor_config']);
        $this->assertSame([
            'schedule' => ['type' => 'crontab', 'value' => '0 * * * *', 'unit' => ''],
            'checkin_margin' => null,
            'max_runtime' => null,
            'timezone' => 'Europe/Vienna',
            'failure_issue_threshold' => null,
            'recovery_threshold' => null,
        ], $start['monitor_config']->toArray());

        $this->assertSame($start['slug'], $finish['slug']);
        $this->assertSame(CheckInStatus::ok(), $finish['status']);
        $this->assertIsFloat($finish['duration']);
        $this->assertSame('check-in-id-1', $finish['check_in_id']);
        $this->assertNull($finish['monitor_config']);
    }

    public function testFailedRun(): void
    {
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new SendDailyReportMessage()));

        $this->consume($this->getScheduledEnvelope(), new \RuntimeException());

        $this->assertCount(2, $this->checkIns);
        $this->assertSame(CheckInStatus::error(), $this->checkIns[1]['status']);
        $this->assertSame('check-in-id-1', $this->checkIns[1]['check_in_id']);
        $this->assertNull($this->checkIns[1]['monitor_config']);
    }

    public function testRunCancelledByAListenerIsNotReported(): void
    {
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new SendDailyReportMessage()));
        $this->dispatcher->addListener(PreRunEvent::class, static function (PreRunEvent $event): void {
            $event->shouldCancel(true);
        }, -2048);

        $this->assertFalse($this->consume($this->getScheduledEnvelope()));
        $this->assertSame([], $this->checkIns);
    }

    public function testRunCancelledByTheScheduleIsNotReported(): void
    {
        // Symfony 8.2+ keeps the listeners of before() on the schedule and runs them after the ones of the application
        $this->schedule = class_exists('Symfony\Component\Messenger\Stamp\RedispatchStamp') ? new Schedule() : new Schedule($this->dispatcher);
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new SendDailyReportMessage()));
        $this->schedule->before(static function (PreRunEvent $event): void {
            $event->shouldCancel(true);
        });

        $this->assertFalse($this->consume($this->getScheduledEnvelope()));
        $this->assertSame([], $this->checkIns);
    }

    public function testFinishWithoutStartIsIgnored(): void
    {
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new SendDailyReportMessage()));

        $this->dispatcher->dispatch(new WorkerMessageHandledEvent($this->getScheduledEnvelope(), 'scheduler_default'));

        $this->assertSame([], $this->checkIns);
    }

    public function testResetKeepsStartedCheckIns(): void
    {
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new SendDailyReportMessage()));
        $envelope = $this->getScheduledEnvelope();
        $listener = new SchedulerListener($this->hub);
        $this->setListener($listener);

        $this->dispatcher->dispatch(new WorkerMessageReceivedEvent($envelope, 'scheduler_default'));
        $listener->reset();
        $this->dispatcher->dispatch(new WorkerMessageHandledEvent($envelope, 'scheduler_default'));

        $this->assertSame([CheckInStatus::inProgress(), CheckInStatus::ok()], array_column($this->checkIns, 'status'));
    }

    public function testOldestStartedCheckInIsDroppedWhenTooManyAreStarted(): void
    {
        $recurringMessage = RecurringMessage::cron('0 * * * *', new SendDailyReportMessage());
        $this->schedule->add($recurringMessage);
        $this->skipCronBeforeCronExpression330();
        $envelopes = [];

        for ($i = 0; $i <= 100; ++$i) {
            $envelopes[] = $envelope = new Envelope(new SendDailyReportMessage(), [new ScheduledStamp($this->createContext($recurringMessage))]);
            $this->dispatcher->dispatch(new WorkerMessageReceivedEvent($envelope, 'scheduler_default'));
        }

        $this->dispatcher->dispatch(new WorkerMessageHandledEvent($envelopes[0], 'scheduler_default'));
        $this->dispatcher->dispatch(new WorkerMessageHandledEvent($envelopes[1], 'scheduler_default'));

        $this->assertCount(102, $this->checkIns);
        $this->assertSame(CheckInStatus::ok(), $this->checkIns[101]['status']);
        $this->assertSame('check-in-id-2', $this->checkIns[101]['check_in_id']);
    }

    public function testMessageSentToAnotherTransportIsNotReported(): void
    {
        $this->setListener(new SchedulerListener($this->hub, $this->createSendersLocator()));
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new RedispatchMessage(new SendDailyReportMessage(), 'async')));

        $this->consume($this->getScheduledEnvelope());

        $this->assertSame([], $this->checkIns);
    }

    public function testRedispatchedMessageIsReportedWhenConsumed(): void
    {
        $message = new SendDailyReportMessage();
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new RedispatchMessage($message, 'async')));
        $stamp = $this->getScheduledEnvelope()->last(ScheduledStamp::class);
        $this->assertNotNull($stamp);

        $this->consume(new Envelope($message, [$stamp]));

        $this->assertSame([CheckInStatus::inProgress(), CheckInStatus::ok()], array_column($this->checkIns, 'status'));
        $this->assertSame('default-send-daily-report-message', $this->checkIns[0]['slug']);
    }

    /**
     * @dataProvider handledRedispatchMessageDataProvider
     *
     * @param string|string[] $transportNames
     */
    public function testRedispatchMessageHandledByTheSchedulerWorkerIsReported($transportNames): void
    {
        $this->setListener(new SchedulerListener($this->hub, $this->createSendersLocator()));
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new RedispatchMessage(new SendDailyReportMessage(), $transportNames)));

        $this->consume($this->getScheduledEnvelope());

        $this->assertSame([CheckInStatus::inProgress(), CheckInStatus::ok()], array_column($this->checkIns, 'status'));
        $this->assertSame('default-send-daily-report-message', $this->checkIns[0]['slug']);
    }

    /**
     * @return iterable<string, array{string|string[]}>
     */
    public function handledRedispatchMessageDataProvider(): iterable
    {
        yield 'sync transport' => ['sync'];
        yield 'no transport and no route' => [[]];
    }

    public function testRedispatchMessageToAnUnknownTransportIsNotReported(): void
    {
        $this->setListener(new SchedulerListener($this->hub, $this->createSendersLocator()));
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new RedispatchMessage(new SendDailyReportMessage(), 'typo')));
        $this->logger->expects($this->once())->method('warning')->with('Failed to send a cron check-in for a scheduled message.');

        $envelope = $this->getScheduledEnvelope();
        $this->consume($envelope);
        $this->consume($envelope);

        $this->assertSame([], $this->checkIns);
    }

    public function testRoutedMessageIsNotReported(): void
    {
        if (!class_exists('Symfony\Component\Messenger\Stamp\RedispatchStamp')) {
            $this->markTestSkipped('This test requires the "symfony/messenger" Composer package (8.2 or newer) to be installed.');
        }

        $this->setListener(new SchedulerListener($this->hub, $this->createSendersLocator([SendDailyReportMessage::class => ['async']])));
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new SendDailyReportMessage()));

        $this->consume($this->getScheduledEnvelope(true));

        $this->assertSame([], $this->checkIns);
    }

    /**
     * @dataProvider routedToTheSchedulerWorkerDataProvider
     *
     * @param array<string, string[]> $routes
     */
    public function testMessageRoutedToTheSchedulerWorkerIsReported(array $routes): void
    {
        $this->setListener(new SchedulerListener($this->hub, $this->createSendersLocator($routes)));
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new SendDailyReportMessage()));

        $this->consume($this->getScheduledEnvelope(true));

        $this->assertSame(['default-send-daily-report-message', 'default-send-daily-report-message'], array_column($this->checkIns, 'slug'));
    }

    /**
     * @return iterable<string, array{array<string, string[]>}>
     */
    public function routedToTheSchedulerWorkerDataProvider(): iterable
    {
        yield 'no route' => [[]];
        yield 'sync transport' => [[SendDailyReportMessage::class => ['sync']]];
    }

    public function testAnonymousMessageIsNotReported(): void
    {
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new StaticMessageProvider([new class {
        }], 'anonymous')));

        $this->consume($this->getScheduledEnvelope());

        $this->assertSame([], $this->checkIns);
    }

    public function testCommandWithAmbiguousLeadingOptionIsNotReported(): void
    {
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new RunCommandMessage('--api-key secret app:send-report')));

        $this->consume($this->getScheduledEnvelope());

        $this->assertSame([], $this->checkIns);
    }

    public function testRetryIsReportedAsItsOwnRun(): void
    {
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new SendDailyReportMessage()));
        $envelope = $this->getScheduledEnvelope();

        $this->consume($envelope, new \RuntimeException());
        $this->consume($envelope->with(new RedeliveryStamp(1)));

        $this->assertSame([CheckInStatus::inProgress(), CheckInStatus::error(), CheckInStatus::inProgress(), CheckInStatus::ok()], array_column($this->checkIns, 'status'));
        $this->assertSame([null, 'check-in-id-1', null, 'check-in-id-3'], array_column($this->checkIns, 'check_in_id'));
        $this->assertSame(['default-send-daily-report-message'], array_unique(array_column($this->checkIns, 'slug')));
    }

    /**
     * @dataProvider retryOfARedispatchedMessageDataProvider
     */
    public function testRetryOfARedispatchedMessageIsReportedWhenConsumed(string $receiverName): void
    {
        $this->setListener(new SchedulerListener($this->hub, $this->createSendersLocator()));
        $message = new SendDailyReportMessage();
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new RedispatchMessage($message, 'async')));
        $stamp = $this->getScheduledEnvelope()->last(ScheduledStamp::class);
        $this->assertNotNull($stamp);
        $envelope = new Envelope($message, [$stamp]);

        $this->consume($envelope, new \RuntimeException(), 'async');
        $retry = $envelope->with(new RedeliveryStamp(1));

        if ('failed' === $receiverName) {
            $retry = $retry->with(new SentToFailureTransportStamp('async'));
        }

        $this->consume($retry, null, $receiverName);

        $this->assertSame([CheckInStatus::inProgress(), CheckInStatus::error(), CheckInStatus::inProgress(), CheckInStatus::ok()], array_column($this->checkIns, 'status'));
        $this->assertSame([null, 'check-in-id-1', null, 'check-in-id-3'], array_column($this->checkIns, 'check_in_id'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public function retryOfARedispatchedMessageDataProvider(): iterable
    {
        yield 'retried by the worker of the transport' => ['async'];
        yield 'retried from the failure transport' => ['failed'];
    }

    public function testRetryOfAMessageSentToAnotherTransportIsNotReported(): void
    {
        $this->setListener(new SchedulerListener($this->hub, $this->createSendersLocator()));
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new RedispatchMessage(new SendDailyReportMessage(), 'async')));

        $this->consume($this->getScheduledEnvelope()->with(new RedeliveryStamp(1)));

        $this->assertSame([], $this->checkIns);
    }

    public function testFailingCheckInIsLoggedAndDoesNotThrow(): void
    {
        $this->logger->expects($this->once())->method('warning')->with('Failed to send a cron check-in for a scheduled message.');

        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')->willReturn(new Options(['logger' => $this->logger]));

        $hub = $this->createMock(HubInterface::class);
        $hub->method('getClient')->willReturn($client);
        $hub->method('captureCheckIn')->willThrowException(new \RuntimeException());

        $this->setListener(new SchedulerListener($hub));
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new SendDailyReportMessage()));

        $this->assertTrue($this->consume($this->getScheduledEnvelope()));
    }

    /**
     * @dataProvider slugDataProvider
     */
    public function testSlug(string $scheduleName, callable $createMessage, string $expectedSlug): void
    {
        $this->schedule->add(RecurringMessage::cron('0 0 * * *', $createMessage()));

        $this->consume($this->getScheduledEnvelope(false, $scheduleName));

        $this->assertCount(2, $this->checkIns);
        $this->assertSame($expectedSlug, $this->checkIns[0]['slug']);
        $this->assertLessThanOrEqual(50, \strlen($this->checkIns[0]['slug']));
    }

    /**
     * @return iterable<string, array{string, callable(): object, string}>
     */
    public function slugDataProvider(): iterable
    {
        yield 'message class' => ['default', static function () { return new SendDailyReportMessage(); }, 'default-send-daily-report-message'];
        yield 'command' => ['default', static function () { return new RunCommandMessage('app:send-report --force'); }, 'default-app-send-report'];
        yield 'quoted command' => ['default', static function () { return new RunCommandMessage("  \"app:send-report\"\tprivate-id --api-key=secret"); }, 'default-app-send-report'];
        yield 'service call' => ['default', static function () { return new ServiceCallMessage('app.report_sender', 'send'); }, 'default-app-report_sender-send'];
        yield 'service call with __invoke' => ['default', static function () { return new ServiceCallMessage('App\Report\Sender'); }, 'default-app-report-sender'];
        yield 'message in an envelope' => ['default', static function () { return new Envelope(new SendDailyReportMessage()); }, 'default-send-daily-report-message'];
        yield 'explicit slug replaces the schedule and message name' => ['reports', static function () { return new Envelope(new SendDailyReportMessage(), [new SentryMonitorStamp('daily_reports')]); }, 'daily_reports'];
        yield 'named schedule' => ['reports', static function () { return new SendDailyReportMessage(); }, 'reports-send-daily-report-message'];
        yield 'long slug' => ['default', static function () { return new RunCommandMessage('app:a-very-long-command-name-with-many-options-and-more --api-key=secret'); }, 'default-app-a-very-long-command-name-with-fafdd943'];
    }

    public function testCustomSlugsDistinguishRunsOfTheSameCommand(): void
    {
        $this->logger->expects($this->never())->method('warning');
        $this->schedule->add(
            RecurringMessage::cron('0 * * * *', new Envelope(new RunCommandMessage('app:send-report first'), [new SentryMonitorStamp('sales-report')])),
            RecurringMessage::cron('0 0 * * *', new Envelope(new RunCommandMessage('app:send-report second'), [new SentryMonitorStamp('stock-report')]))
        );

        foreach ($this->getScheduledEnvelopes() as $envelope) {
            $this->consume($envelope);
        }

        $this->assertEqualsCanonicalizing(['sales-report', 'sales-report', 'stock-report', 'stock-report'], array_column($this->checkIns, 'slug'));
    }

    public function testCustomSlugSurvivesSerializationAndFailure(): void
    {
        $slug = str_repeat('a', 50);
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new Envelope(new SendDailyReportMessage(), [new SentryMonitorStamp($slug)])));
        $serializer = new PhpSerializer();
        $envelope = $serializer->decode($serializer->encode($this->getScheduledEnvelope()));

        $this->consume($envelope, new \RuntimeException(), 'async');

        $this->assertSame([$slug, $slug], array_column($this->checkIns, 'slug'));
        $this->assertSame([CheckInStatus::inProgress(), CheckInStatus::error()], array_column($this->checkIns, 'status'));
    }

    public function testCustomSlugDoesNotEnableMonitoringAfterAnEndDateIsSet(): void
    {
        $envelope = new Envelope(new SendDailyReportMessage(), [new SentryMonitorStamp('daily-report')]);
        $this->runPreRunEvents(RecurringMessage::every('5 minutes', $envelope, null, '2026-02-01 UTC'));

        $this->assertSame([], $this->checkIns);
    }

    /**
     * @dataProvider customMonitorSlugDataProvider
     */
    public function testCustomMonitorSlugIsNormalized(string $slug, string $expectedSlug): void
    {
        // @phpstan-ignore argument.type (Exercise the runtime fallback for malformed slugs.)
        $stamp = new SentryMonitorStamp($slug);
        $this->schedule->add(RecurringMessage::every('1 hour', new Envelope(new SendDailyReportMessage(), [$stamp]), '2026-01-01 00:00 UTC'));

        $this->assertTrue($this->consume($this->getScheduledEnvelope()));
        $this->assertSame([$expectedSlug, $expectedSlug], array_column($this->checkIns, 'slug'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public function customMonitorSlugDataProvider(): iterable
    {
        $default = 'default-send-daily-report-message';

        yield 'empty' => ['', $default];
        yield 'only separators' => ['__---__', $default];
        yield 'numeric' => ['123', $default];
        yield 'command arguments' => ['report --token=secret', $default];
        yield 'command option with separate value' => ['report --token secret', $default];
        yield 'mixed case and punctuation' => ['  Daily...Report! ', 'daily-report'];
        yield 'mixed separators' => ['  --daily__--report--  ', 'daily_report'];
        yield 'repeated separators' => ['--bookkeeper___22---reports_', 'bookkeeper_22-reports'];
        yield 'normalize before truncating' => [str_repeat('-', 60) . 'daily' . str_repeat('-', 60) . 'report', 'daily-report'];
        yield 'too long' => [str_repeat('a', 50) . 'b', str_repeat('a', 50)];
        yield 'cut at a separator' => [str_repeat('a', 49) . '-b', str_repeat('a', 49)];
        yield 'numeric after truncation' => [str_repeat('1', 50) . 'a', $default];
    }

    public function testTruncatedSlugsDoNotPreventEitherJobFromRunning(): void
    {
        $prefix = str_repeat('a', 50);
        $this->logger->expects($this->once())->method('warning')->with($this->stringContains($prefix));

        foreach (['-sales', '-stock'] as $suffix) {
            $envelope = new Envelope(new SendDailyReportMessage(), [new SentryMonitorStamp($prefix . $suffix)]);
            $this->schedule->add(RecurringMessage::every('1 hour', $envelope, '2026-01-01 00:00 UTC'));
        }

        $envelopes = $this->getScheduledEnvelopes();
        $this->assertCount(2, $envelopes);

        foreach ($envelopes as $envelope) {
            $this->assertTrue($this->consume($envelope));
        }

        $this->assertSame([], $this->checkIns);
    }

    /**
     * @dataProvider sharedSlugDataProvider
     */
    public function testMessagesThatShareASlugAreNotReported(callable $createFirst, callable $createSecond, string $sharedSlug): void
    {
        $this->setListener(new SchedulerListener($this->hub, $this->createSendersLocator()));
        $this->logger->expects($this->once())
            ->method('warning')
            ->with(\sprintf('Not monitoring the scheduled messages with the slug "%s" because more than one recurring message uses it. Use SentryMonitorStamp to give each message a distinct slug.', $sharedSlug));

        $this->schedule->add(
            RecurringMessage::cron('0 * * * *', $createFirst()),
            RecurringMessage::cron('0 0 * * *', $createSecond()),
            RecurringMessage::cron('0 0 * * *', new RunCommandMessage('app:other'))
        );
        $envelopes = $this->getScheduledEnvelopes();

        foreach (array_merge($envelopes, $envelopes) as $envelope) {
            $this->consume($envelope);
        }

        $this->assertSame(array_fill(0, 4, 'default-app-other'), array_column($this->checkIns, 'slug'));
    }

    /**
     * @return iterable<string, array{callable(): object, callable(): object, string}>
     */
    public function sharedSlugDataProvider(): iterable
    {
        $report = static function (): object { return new SendDailyReportMessage(); };
        $custom = static function (): object { return new Envelope(new RunCommandMessage('app:custom'), [new SentryMonitorStamp('default-send-daily-report-message')]); };
        $command = static function (string $command): callable {
            return static function () use ($command): object { return new RunCommandMessage($command); };
        };

        yield 'message class' => [$report, $report, 'default-send-daily-report-message'];
        yield 'explicit and generated slug' => [$custom, $report, 'default-send-daily-report-message'];
        yield 'two explicit slugs' => [$custom, $custom, 'default-send-daily-report-message'];
        yield 'command' => [$command('app:send-report'), $command('app:send-report'), 'default-app-send-report'];
        yield 'command with different arguments' => [$command('app:send-report first'), $command('app:send-report second'), 'default-app-send-report'];
        yield 'redispatched message' => [static function (): object { return new RedispatchMessage(new SendDailyReportMessage(), 'async'); }, $report, 'default-send-daily-report-message'];
    }

    public function testLongSlugsThatShareAPrefixAreReported(): void
    {
        $this->schedule->add(
            RecurringMessage::cron('0 * * * *', new RunCommandMessage('app:a-very-long-command-name-with-many-options-first')),
            RecurringMessage::cron('0 0 * * *', new RunCommandMessage('app:a-very-long-command-name-with-many-options-second'))
        );

        foreach ($this->getScheduledEnvelopes() as $envelope) {
            $this->consume($envelope);
        }

        $this->assertSame([
            'default-app-a-very-long-command-name-with-d839cfb0',
            'default-app-a-very-long-command-name-with-d839cfb0',
            'default-app-a-very-long-command-name-with-883b2e93',
            'default-app-a-very-long-command-name-with-883b2e93',
        ], array_column($this->checkIns, 'slug'));
    }

    /**
     * @dataProvider excludedMessageDataProvider
     */
    public function testExcludedMessageIsNotReported(?string $command, bool $isExcluded): void
    {
        $this->schedule->add(RecurringMessage::cron('0 0 * * *', null !== $command ? new RunCommandMessage($command) : new SendDailyReportMessage()));

        $this->consume($this->getScheduledEnvelope());

        $this->assertCount($isExcluded ? 0 : 2, $this->checkIns);
    }

    /**
     * @return iterable<string, array{string|null, bool}>
     */
    public function excludedMessageDataProvider(): iterable
    {
        yield 'command name' => ['app:excluded --force', true];
        yield 'quoted command name' => ['"app:excluded" --force', true];
        yield 'tab after command name' => ["app:excluded\t--force", true];
        yield 'quoted command with a similar name' => ['"app:excluded-extra" --force', false];
        yield 'slug pattern' => ['cleanup', true];
        yield 'other command' => ['app:included', false];
        yield 'other message class' => [null, false];
    }

    /**
     * @dataProvider excludedMessageClassDataProvider
     */
    public function testExcludedMessageClassIsNotReported(string $excluded): void
    {
        $this->setListener(new SchedulerListener($this->hub, null, [$excluded]));
        $this->schedule->add(RecurringMessage::cron('0 0 * * *', new SendDailyReportMessage()));

        $this->consume($this->getScheduledEnvelope());

        $this->assertSame([], $this->checkIns);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public function excludedMessageClassDataProvider(): iterable
    {
        yield 'message class' => [SendDailyReportMessage::class];
        yield 'message class with a leading backslash' => ['\\' . SendDailyReportMessage::class];
        yield 'slug' => ['default-send-daily-report-message'];
        yield 'regular expression' => ['/report-message$/'];
        yield 'regular expression with flags' => ['/^DEFAULT-SEND-/i'];
    }

    /**
     * @dataProvider commandOrServiceCallClassDataProvider
     */
    public function testCommandOrServiceCallClassDoesNotExclude(callable $createMessage, string $excluded): void
    {
        $this->setListener(new SchedulerListener($this->hub, null, [$excluded]));
        $this->schedule->add(RecurringMessage::cron('0 0 * * *', $createMessage()));

        $this->consume($this->getScheduledEnvelope());

        $this->assertCount(2, $this->checkIns);
    }

    /**
     * @return iterable<string, array{callable(): object, string}>
     */
    public function commandOrServiceCallClassDataProvider(): iterable
    {
        $command = static function (): object { return new RunCommandMessage('app:send-report'); };

        yield 'command' => [$command, RunCommandMessage::class];
        yield 'command with a regular expression' => [$command, '/RunCommandMessage$/'];
        yield 'service call' => [static function (): object { return new ServiceCallMessage('app.report_sender', 'send'); }, ServiceCallMessage::class];
    }

    public function testInvalidRegularExpressionIsLoggedAndIgnored(): void
    {
        $this->logger->expects($this->once())
            ->method('warning')
            ->with('Ignoring the invalid regular expression "/[/" in the excluded messages of the scheduler.');

        $this->setListener(new SchedulerListener($this->hub, null, ['/[/']));
        $this->schedule->add(RecurringMessage::cron('0 0 * * *', new SendDailyReportMessage()));

        $envelope = $this->getScheduledEnvelope();
        $this->consume($envelope);
        $this->consume($envelope);

        $this->assertSame([CheckInStatus::inProgress(), CheckInStatus::ok(), CheckInStatus::inProgress(), CheckInStatus::ok()], array_column($this->checkIns, 'status'));
    }

    public function testExcludedMessageDoesNotShareItsSlug(): void
    {
        $this->logger->expects($this->never())->method('warning');

        $this->setListener(new SchedulerListener($this->hub, null, ['app:send-report -all']));
        $this->schedule->add(
            RecurringMessage::cron('0 * * * *', new RunCommandMessage('app:send-report --all')),
            RecurringMessage::cron('0 0 * * *', new RunCommandMessage('app:send-report -all'))
        );

        foreach ($this->getScheduledEnvelopes() as $envelope) {
            $this->consume($envelope);
        }

        $this->assertSame(['default-app-send-report', 'default-app-send-report'], array_column($this->checkIns, 'slug'));
    }

    public function testCustomSlugsRespectExclusions(): void
    {
        $this->setListener(new SchedulerListener($this->hub, null, ['sales-report', 'app:excluded', SendDailyReportMessage::class]));
        $this->schedule->add(
            RecurringMessage::cron('0 * * * *', new Envelope(new RunCommandMessage('app:send-report'), [new SentryMonitorStamp('sales--report')])),
            RecurringMessage::cron('0 * * * *', new Envelope(new RunCommandMessage('app:excluded --force'), [new SentryMonitorStamp('other-report')])),
            RecurringMessage::cron('0 * * * *', new Envelope(new SendDailyReportMessage(), [new SentryMonitorStamp('daily-report')]))
        );

        foreach ($this->getScheduledEnvelopes() as $envelope) {
            $this->consume($envelope);
        }

        $this->assertSame([], $this->checkIns);
    }

    public function testScheduleOfMessageThatCrossedATransport(): void
    {
        $message = new SendDailyReportMessage();
        $recurringMessage = RecurringMessage::cron('0 3 * * *', $message, 'Europe/Vienna');
        $context = $this->createContext($recurringMessage);

        // Symfony keeps only the trigger's description when it serializes the context
        $trigger = new CallbackTrigger(static function (): ?\DateTimeImmutable {
            throw new \LogicException('Not possible to get next run date from a deserialized trigger.');
        }, (string) $recurringMessage->getTrigger());
        $context = new MessageContext($context->name, $context->id, $trigger, $context->triggeredAt, $context->nextTriggerAt);

        $this->runPreRunEvents($recurringMessage, $context);

        $monitorConfig = $this->checkIns[0]['monitor_config'];

        $this->assertNotNull($monitorConfig);
        $this->assertSame('0 3 * * *', $monitorConfig->getSchedule()->getValue());
        $this->assertSame('Europe/Vienna', $monitorConfig->getTimezone());
    }

    public function testJitterDoesNotSetCheckInMargin(): void
    {
        $this->runPreRunEvents(RecurringMessage::cron('0 * * * *', new SendDailyReportMessage())->withJitter(90)->withJitter(30));

        $monitorConfig = $this->checkIns[0]['monitor_config'];

        $this->assertNotNull($monitorConfig);
        $this->assertSame('0 * * * *', $monitorConfig->getSchedule()->getValue());
        $this->assertNull($monitorConfig->getCheckinMargin());
    }

    /**
     * @dataProvider timezoneDataProvider
     */
    public function testTimezone(string $timezone, ?string $expectedTimezone): void
    {
        if (null === $expectedTimezone) {
            $this->logger->expects($this->once())->method('debug')->with('Not monitoring the scheduled messages with the slug "default-send-daily-report-message" because Sentry can\'t determine a supported timezone for their cron expression.');
        }

        $this->runPreRunEvents(RecurringMessage::cron('0 3 * * *', new SendDailyReportMessage(), $timezone));

        $this->assertCount(null === $expectedTimezone ? 0 : 1, $this->checkIns);

        $monitorConfig = $this->checkIns[0]['monitor_config'] ?? null;

        $this->assertSame($expectedTimezone, null !== $monitorConfig ? $monitorConfig->getTimezone() : null);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public function timezoneDataProvider(): iterable
    {
        yield 'identifier' => ['America/New_York', 'America/New_York'];
        yield 'UTC' => ['UTC', 'UTC'];
        yield 'zero offset' => ['+00:00', 'UTC'];
        yield 'positive offset' => ['+05:00', 'Etc/GMT-5'];
        yield 'negative offset' => ['-03:00', 'Etc/GMT+3'];
        yield 'abbreviation' => ['CEST', 'Etc/GMT-2'];
        yield 'half hour offset' => ['+05:30', null];
    }

    public function testCronWithWeekdayNamesAndStepIsNotMonitored(): void
    {
        // Older cron-expression versions can't compute the run dates, so build the context by hand
        $recurringMessage = RecurringMessage::trigger(CronExpressionTrigger::fromSpec('0 0 * * MON-FRI/2'), new SendDailyReportMessage());
        $context = new MessageContext('default', $recurringMessage->getId(), $recurringMessage->getTrigger(), new \DateTimeImmutable('2026-01-02 00:00:00', new \DateTimeZone('UTC')));

        $this->runPreRunEvents($recurringMessage, $context);

        $this->assertSame([], $this->checkIns);
    }

    /**
     * @dataProvider cronReadDifferentlyDataProvider
     */
    public function testCronThatSentryReadsDifferentlyIsNotMonitored(string $expression): void
    {
        $this->logger->expects($this->never())->method('warning');
        $this->logger->expects($this->once())->method('debug')->with('Not monitoring the scheduled messages with the slug "default-send-daily-report-message" because Sentry can\'t reliably match their cron expression.');

        try {
            $trigger = CronExpressionTrigger::fromSpec($expression);
        } catch (\InvalidArgumentException $exception) {
            $this->markTestSkipped('This version of dragonmantank/cron-expression rejects the expression.');
        }

        // Some cron-expression versions can't compute the run dates, so build the context by hand
        $recurringMessage = RecurringMessage::trigger($trigger, new SendDailyReportMessage());
        $this->runPreRunEvents($recurringMessage, new MessageContext('default', $recurringMessage->getId(), $trigger, new \DateTimeImmutable('2026-01-02 00:00:00', new \DateTimeZone('UTC'))));

        $this->assertSame([], $this->checkIns);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public function cronReadDifferentlyDataProvider(): iterable
    {
        yield 'descending hour list' => ['0 22,6 * * *'];
        yield 'hour range before an earlier hour' => ['0 20,9-17 * * *'];
        yield 'hour step before an earlier hour' => ['0 */6,3 * * *'];
        yield 'descending minute list' => ['30,0 * * * *'];
        yield 'minute list and a range' => ['5,10-15 * * * *'];
        yield 'minute list and a step' => ['*/20,5 * * * *'];
        yield 'single-value range and a step' => ['0 5-5/2 * * *'];
        yield 'sunday range from 0' => ['0 0 * * 0-0'];
        yield 'sunday range from 7' => ['0 0 * * 7-7'];
        yield 'whole week range and a step' => ['0 0 * * 0-7/2'];
    }

    /**
     * @dataProvider stepLongerThanItsRangeDataProvider
     */
    public function testCronListWithAStepLongerThanItsRange(string $expression, ?string $expectedCrontab): void
    {
        try {
            $trigger = CronExpressionTrigger::fromSpec($expression);
            $trigger->getNextRunDate(new \DateTimeImmutable());
        } catch (\Throwable $exception) {
            $this->markTestSkipped('This version of dragonmantank/cron-expression can\'t run the expression.');
        }

        $this->runPreRunEvents(RecurringMessage::trigger($trigger, new SendDailyReportMessage()));

        $monitorConfig = $this->checkIns[0]['monitor_config'] ?? null;

        $this->assertSame($expectedCrontab, null !== $monitorConfig ? $monitorConfig->getSchedule()->getValue() : null);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public function stepLongerThanItsRangeDataProvider(): iterable
    {
        yield 'before a later hour' => ['0 8-9/2,12 * * *', '0 8-9/2,12 * * *'];
        yield 'after an earlier hour' => ['0 1,8-9/2 * * *', '0 1,8-9/2 * * *'];
        yield 'before an earlier hour' => ['0 10-11/5,6 * * *', null];
    }

    public function testCronIsNotMonitoredBeforeCronExpression330(): void
    {
        if (self::isCronMonitored()) {
            $this->markTestSkipped('This test requires dragonmantank/cron-expression older than 3.3.0.');
        }

        $this->logger->expects($this->once())->method('debug')->with('Not monitoring the scheduled messages with the slug "default-send-daily-report-message" because Sentry requires dragonmantank/cron-expression 3.3.0 or later to monitor cron expressions.');
        $recurringMessage = RecurringMessage::cron('0 * * * *', new SendDailyReportMessage());
        $this->schedule->add($recurringMessage);
        $context = $this->createContext($recurringMessage);

        $this->dispatcher->dispatch(new WorkerMessageReceivedEvent(new Envelope(new SendDailyReportMessage(), [new ScheduledStamp($context)]), 'scheduler_default'));

        $this->assertSame([], $this->checkIns);
    }

    public function testHashedCronExpression(): void
    {
        $recurringMessage = RecurringMessage::cron('#midnight', new RunCommandMessage('app:send-report'));
        $this->runPreRunEvents($recurringMessage);

        $this->assertNotNull($this->checkIns[0]['monitor_config']);
        $this->assertSame((string) $recurringMessage->getTrigger(), $this->checkIns[0]['monitor_config']->getSchedule()->getValue());
    }

    /**
     * @dataProvider scheduleDataProvider
     *
     * @param array<string, mixed>|null $expectedSchedule
     */
    public function testSchedule(callable $createTrigger, ?array $expectedSchedule): void
    {
        $this->logger->expects(null === $expectedSchedule ? $this->once() : $this->never())->method('debug');
        $this->runPreRunEvents(RecurringMessage::trigger($createTrigger(), new SendDailyReportMessage()));

        $this->assertCount(null === $expectedSchedule ? 0 : 1, $this->checkIns);

        $monitorConfig = $this->checkIns[0]['monitor_config'] ?? null;

        $this->assertSame($expectedSchedule, null !== $monitorConfig ? $monitorConfig->getSchedule()->toArray() : null);
    }

    /**
     * @return iterable<string, array{callable(): TriggerInterface, array<string, mixed>|null}>
     */
    public function scheduleDataProvider(): iterable
    {
        $crontab = static function (string $value): array {
            return ['type' => 'crontab', 'value' => $value, 'unit' => ''];
        };
        $interval = static function (int $value, string $unit): array {
            return ['type' => 'interval', 'value' => $value, 'unit' => $unit];
        };
        $excluded = static function (TriggerInterface $trigger): TriggerInterface {
            return new ExcludeTimeTrigger($trigger, new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable('2026-06-02'));
        };

        yield 'cron' => [static function () { return CronExpressionTrigger::fromSpec('15 * * * 1'); }, $crontab('15 * * * 1')];
        yield 'cron alias' => [static function () { return CronExpressionTrigger::fromSpec('@daily'); }, $crontab('0 0 * * *')];
        yield 'cron with names' => [static function () { return CronExpressionTrigger::fromSpec('0 9 * JAN-JUN mon-fri'); }, $crontab('0 9 * JAN-JUN mon-fri')];
        yield 'cron with steps and lists' => [static function () { return CronExpressionTrigger::fromSpec('*/15 8-18/2 1,15 * *'); }, $crontab('*/15 8-18/2 1,15 * *')];
        yield 'cron with both days' => [static function () { return CronExpressionTrigger::fromSpec('0 0 1-7 * 1'); }, $crontab('0 0 1-7 * 1')];
        yield 'cron last day of month' => [static function () { return CronExpressionTrigger::fromSpec('0 0 L * *'); }, $crontab('0 0 L * *')];
        yield 'cron last friday' => [static function () { return CronExpressionTrigger::fromSpec('0 0 * * 5L'); }, $crontab('0 0 * * 5L')];
        yield 'cron second friday' => [static function () { return CronExpressionTrigger::fromSpec('0 0 * * FRI#2', 'context'); }, $crontab('0 0 * * FRI#2')];
        yield 'cron question mark' => [static function () { return CronExpressionTrigger::fromSpec('0 0 ? * MON'); }, $crontab('0 0 * * MON')];
        yield 'cron with jitter' => [static function () { return new JitterTrigger(CronExpressionTrigger::fromSpec('0 * * * *')); }, $crontab('0 * * * *')];
        yield 'cron last weekday of month' => [static function () { return CronExpressionTrigger::fromSpec('0 0 LW * *'); }, null];
        yield 'cron nearest weekday' => [static function () { return CronExpressionTrigger::fromSpec('0 0 15W * *'); }, null];
        yield 'cron last friday by name' => [static function () { return CronExpressionTrigger::fromSpec('0 0 * * FRIL'); }, null];
        yield 'cron day step and weekday' => [static function () { return CronExpressionTrigger::fromSpec('0 0 */2 * 1'); }, null];
        yield 'cron day and weekday step' => [static function () { return CronExpressionTrigger::fromSpec('0 0 1 * */2'); }, null];
        yield 'cron with a reversed range' => [static function () { return CronExpressionTrigger::fromSpec('0 1,22-2 * * *'); }, null];
        yield 'cron with a step longer than the field' => [static function () { return CronExpressionTrigger::fromSpec('*/90 * * * *'); }, null];
        yield 'cron with a weekday range ending on sunday' => [static function () { return CronExpressionTrigger::fromSpec('0 0 * * SAT-SUN'); }, null];
        yield 'cron with ascending minute and hour lists' => [static function () { return CronExpressionTrigger::fromSpec('0,30 6,9-17,20 * * *'); }, $crontab('0,30 6,9-17,20 * * *')];
        yield 'cron with excluded time' => [static function () use ($excluded) { return $excluded(CronExpressionTrigger::fromSpec('0 * * * *')); }, null];
        yield 'cron with jitter and excluded time' => [static function () use ($excluded) { return new JitterTrigger($excluded(CronExpressionTrigger::fromSpec('0 * * * *'))); }, null];
        yield 'every minute' => [static function () { return new PeriodicalTrigger(60); }, $interval(1, 'minute')];
        yield 'every 5 minutes' => [static function () { return new PeriodicalTrigger('PT5M'); }, $interval(5, 'minute')];
        yield 'every 90 minutes' => [static function () { return new PeriodicalTrigger('90 minutes'); }, $interval(90, 'minute')];
        yield 'every 2 hours' => [static function () { return new PeriodicalTrigger('2 hours'); }, $interval(2, 'hour')];
        yield 'every hour' => [static function () { return new PeriodicalTrigger('1 hour'); }, $interval(1, 'hour')];
        yield 'every hour in seconds' => [static function () { return new PeriodicalTrigger(3600); }, $interval(1, 'hour')];
        yield 'every hour with jitter' => [static function () { return new JitterTrigger(new PeriodicalTrigger('1 hour')); }, $interval(1, 'hour')];
        yield 'fixed interval with only a start date' => [static function () { return new PeriodicalTrigger('1 hour', '2026-01-01 09:00 UTC'); }, $interval(1, 'hour')];
        yield 'calendar interval with an end date' => [static function () { return new PeriodicalTrigger('1 day', '2026-01-01 09:00 Europe/Vienna', new \DateTimeImmutable('2026-02-01 Europe/Vienna')); }, null];
        yield 'interval with jitter and an end date' => [static function () { return new JitterTrigger(new PeriodicalTrigger('1 hour', null, '2026-02-01 UTC')); }, null];
        // Newer Symfony versions read ISO day intervals as calendar intervals, which keep the time of day
        $isoDaysAreCalendar = class_exists(PeriodicalTrigger::class) && 'every P1D' === (string) new PeriodicalTrigger('P1D');

        yield 'every day' => [static function () { return new PeriodicalTrigger('P1D'); }, $isoDaysAreCalendar ? $crontab('0 0 * * *') : $interval(1, 'day')];
        yield 'every week' => [static function () { return new PeriodicalTrigger('P1W'); }, $isoDaysAreCalendar ? $crontab('0 0 * * 4') : $interval(1, 'week')];
        yield 'every 30 seconds' => [static function () { return new PeriodicalTrigger(30); }, null];
        yield 'every 90 seconds' => [static function () { return new PeriodicalTrigger(90); }, null];
        yield 'periodical subclass' => [static function () { return new class(3600) extends PeriodicalTrigger {}; }, null];
        yield 'callback' => [static function () {
            return new CallbackTrigger(static function (\DateTimeImmutable $run): \DateTimeImmutable {
                return $run->modify('+1 hour');
            }, 'hourly');
        }, null];
    }

    /**
     * @dataProvider skippedScheduleDataProvider
     */
    public function testSkippedScheduleLogsItsReason(callable $createTrigger, string $expectedReason): void
    {
        $this->logger->expects($this->once())->method('debug')->with(\sprintf('Not monitoring the scheduled messages with the slug "default-send-daily-report-message" because %s', $expectedReason));

        $this->runPreRunEvents(RecurringMessage::trigger($createTrigger(), new SendDailyReportMessage()));

        $this->assertSame([], $this->checkIns);
    }

    /**
     * @return iterable<string, array{callable(): TriggerInterface, string}>
     */
    public function skippedScheduleDataProvider(): iterable
    {
        yield 'unsupported decorator' => [static function () {
            return new ExcludeTimeTrigger(new PeriodicalTrigger('1 hour'), new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable('2026-06-02'));
        }, 'Sentry doesn\'t support this trigger decorator.'];
        yield 'sub-minute interval' => [static function () { return new PeriodicalTrigger(30); }, 'Sentry requires fixed intervals of one or more whole minutes.'];
        yield 'callback' => [static function () {
            return new CallbackTrigger(static function (\DateTimeImmutable $run): \DateTimeImmutable {
                return $run->modify('+1 hour');
            }, 'hourly');
        }, 'Sentry can\'t express their schedule.'];
    }

    /**
     * @dataProvider calendarIntervalDataProvider
     *
     * @param array<string, mixed>|null $expectedSchedule
     */
    public function testCalendarInterval(string $interval, string $from, ?array $expectedSchedule, ?string $expectedTimezone = null): void
    {
        if (null === $expectedSchedule) {
            $this->logger->expects($this->once())->method('debug')->with('Not monitoring the scheduled messages with the slug "default-send-daily-report-message" because Sentry can\'t express their calendar interval.');
        }

        $trigger = new PeriodicalTrigger($interval, new \DateTimeImmutable($from));
        $this->runPreRunEvents(RecurringMessage::trigger($trigger, new SendDailyReportMessage()));

        $this->assertCount(null === $expectedSchedule ? 0 : 1, $this->checkIns);

        $monitorConfig = $this->checkIns[0]['monitor_config'] ?? null;

        $this->assertSame($expectedSchedule, null !== $monitorConfig ? $monitorConfig->getSchedule()->toArray() : null);
        $this->assertSame($expectedTimezone, null !== $monitorConfig ? $monitorConfig->getTimezone() : null);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>|null, 3?: string|null}>
     */
    public function calendarIntervalDataProvider(): iterable
    {
        $crontab = static function (string $value): array {
            return ['type' => 'crontab', 'value' => $value, 'unit' => ''];
        };
        $interval = static function (int $value, string $unit): array {
            return ['type' => 'interval', 'value' => $value, 'unit' => $unit];
        };

        yield 'day' => ['1 day', '2026-01-05 13:47 Europe/Vienna', $crontab('47 13 * * *'), 'Europe/Vienna'];
        yield 'week' => ['1 week', '2026-01-05 13:47 Europe/Vienna', $crontab('47 13 * * 1'), 'Europe/Vienna'];
        yield 'month' => ['1 month', '2026-01-15 08:05 UTC', $crontab('5 8 15 * *'), 'UTC'];
        yield 'quarter' => ['3 months', '2026-05-15 08:05 UTC', $crontab('5 8 15 2,5,8,11 *'), 'UTC'];
        yield 'year' => ['1 year', '2026-03-10 08:05 UTC', $crontab('5 8 10 3 *'), 'UTC'];
        yield 'days without DST' => ['2 days', '2026-01-05 13:47 UTC', $interval(2, 'day')];
        yield 'weeks without DST' => ['2 weeks', '2026-01-05 13:47 +02:00', $interval(2, 'week')];
        yield 'days with DST' => ['2 days', '2026-01-05 13:47 Europe/Vienna', null];
        yield 'month from a day some months lack' => ['1 month', '2026-01-31 08:05 UTC', null];
        yield 'months that do not divide a year' => ['5 months', '2026-01-15 08:05 UTC', null];
        yield 'day and hours' => ['1 day 2 hours', '2026-01-05 13:47 UTC', null];
        yield 'relative weekday' => ['next monday', '2026-01-05 13:47 UTC', null];
    }

    public function testCalendarIntervalObject(): void
    {
        $this->runPreRunEvents(RecurringMessage::trigger(new PeriodicalTrigger(new \DateInterval('P1D'), new \DateTimeImmutable('2026-01-05 13:47 UTC')), new SendDailyReportMessage()));

        $monitorConfig = $this->checkIns[0]['monitor_config'];

        $this->assertNotNull($monitorConfig);
        $this->assertSame('47 13 * * *', $monitorConfig->getSchedule()->getValue());
    }

    public function testCalendarIntervalKeepsTheTimeOfDayAcrossDst(): void
    {
        // Europe/Vienna moves to summer time on 2026-03-29
        $this->assertSame(['47 13 * * *', '47 13 * * *', '47 13 * * *', '47 13 * * *'], $this->runCalendarInterval('2026-03-27 13:47'));
    }

    public function testCalendarIntervalStartingInADstGapHourMovesToTheNextHour(): void
    {
        // 02:30 doesn't exist on 2026-03-29 in Europe/Vienna, so Symfony runs at 03:30 from then on
        $this->assertSame(['30 2 * * *', '30 3 * * *', '30 3 * * *', '30 3 * * *'], $this->runCalendarInterval('2026-03-27 02:30'));
    }

    public function testCalendarIntervalWithJitterStartingInADstGapHourIsNotMonitoredAfterTheGap(): void
    {
        $this->assertSame(['30 2 * * *', null, null, null], $this->runCalendarInterval('2026-03-27 02:30', true));
    }

    public function testCalendarIntervalWithoutStartUsesTheRunTime(): void
    {
        $recurringMessage = RecurringMessage::every('1 day', new SendDailyReportMessage());
        $context = new MessageContext('default', $recurringMessage->getId(), $recurringMessage->getTrigger(), new \DateTimeImmutable('2026-01-02 06:30 Europe/Paris'));

        $this->runPreRunEvents($recurringMessage, $context);

        $monitorConfig = $this->checkIns[0]['monitor_config'];

        $this->assertNotNull($monitorConfig);
        $this->assertSame('30 6 * * *', $monitorConfig->getSchedule()->getValue());
        $this->assertSame('Europe/Paris', $monitorConfig->getTimezone());
    }

    public function testSkippedSchedulesAreLoggedOncePerSlugAndReasonAcrossResets(): void
    {
        $listener = new SchedulerListener($this->hub);
        $this->setListener($listener);
        $messages = [];
        $this->logger->method('debug')->willReturnCallback(static function (string $message) use (&$messages): void {
            $messages[] = $message;
        });

        $this->schedule->add(
            RecurringMessage::every('5 minutes', new SendDailyReportMessage(), '2026-01-01 00:00 UTC', '2026-01-01 00:20 UTC'),
            RecurringMessage::every('5 minutes', new RunCommandMessage('app:other'), '2026-01-01 00:00 UTC', '2026-01-01 00:20 UTC'),
            RecurringMessage::every(90, new SendDailyReportMessage())
        );

        foreach ($this->getScheduledEnvelopes() as $envelope) {
            $this->consume($envelope);
            $listener->reset();
        }

        $this->assertSame([], $this->checkIns);
        $this->assertEqualsCanonicalizing([
            'Not monitoring the scheduled messages with the slug "default-send-daily-report-message" because Sentry would expect check-ins after the schedule ends.',
            'Not monitoring the scheduled messages with the slug "default-app-other" because Sentry would expect check-ins after the schedule ends.',
            'Not monitoring the scheduled messages with the slug "default-send-daily-report-message" because Sentry requires fixed intervals of one or more whole minutes.',
        ], $messages);
    }

    public function testOnlyTheOpenEndedMessageIsMonitoredWhenSlugsMatch(): void
    {
        $this->logger->expects($this->never())->method('warning');

        $this->runPreRunEvents(RecurringMessage::every('5 minutes', new SendDailyReportMessage(), null, '2026-02-01 UTC'));
        $this->runPreRunEvents(RecurringMessage::every('1 hour', new SendDailyReportMessage()));

        $this->assertCount(1, $this->checkIns);
        $this->assertNotNull($this->checkIns[0]['monitor_config']);
        $this->assertSame(['type' => 'interval', 'value' => 1, 'unit' => 'hour'], $this->checkIns[0]['monitor_config']->getSchedule()->toArray());
    }

    public function testFixedIntervalWithoutStartKeepsItsStart(): void
    {
        $recurringMessage = RecurringMessage::every('1 hour', new SendDailyReportMessage());
        $trigger = $recurringMessage->getTrigger();
        $context = new MessageContext('default', $recurringMessage->getId(), $trigger, new \DateTimeImmutable('2026-01-02 06:30 UTC'));

        $this->runPreRunEvents($recurringMessage, $context);

        $monitorConfig = $this->checkIns[0]['monitor_config'];

        $this->assertNotNull($monitorConfig);
        $this->assertSame(1, $monitorConfig->getSchedule()->getValue());
        $this->assertEquals(new \DateTimeImmutable('2026-03-01 11:00 UTC'), $trigger->getNextRunDate(new \DateTimeImmutable('2026-03-01 10:00 UTC')));
    }

    public function testCalendarIntervalWithJitter(): void
    {
        $this->runPreRunEvents(RecurringMessage::every('1 day', new SendDailyReportMessage(), '2026-01-05 13:47 UTC')->withJitter(120));

        $monitorConfig = $this->checkIns[0]['monitor_config'];

        $this->assertNotNull($monitorConfig);
        $this->assertSame('47 13 * * *', $monitorConfig->getSchedule()->getValue());
        $this->assertNull($monitorConfig->getCheckinMargin());
    }

    public function testMessageOfAnotherProviderIsReported(): void
    {
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new CallbackMessageProvider(static function (): iterable {
            return [new SendDailyReportMessage()];
        }, 'reports')));

        $this->consume($this->getScheduledEnvelope());

        $this->assertSame(['default-send-daily-report-message', 'default-send-daily-report-message'], array_column($this->checkIns, 'slug'));
    }

    public function testMessageOfAnotherProviderThatSharesASlugIsNotReported(): void
    {
        $this->logger->expects($this->once())
            ->method('warning')
            ->with('Not monitoring the scheduled messages with the slug "default-send-daily-report-message" because more than one recurring message uses it. Use SentryMonitorStamp to give each message a distinct slug.');

        $this->schedule->add(
            RecurringMessage::cron('0 0 * * *', new SendDailyReportMessage()),
            RecurringMessage::cron('0 * * * *', new CallbackMessageProvider(static function (): iterable {
                return [new SendDailyReportMessage(), new RunCommandMessage('app:other')];
            }, 'reports'))
        );

        $staticId = $this->schedule->getRecurringMessages()[0]->getId();

        foreach ($this->getScheduledEnvelopes() as $envelope) {
            $stamp = $envelope->last(ScheduledStamp::class);
            $this->assertNotNull($stamp);

            if ($stamp->messageContext->id !== $staticId) {
                $this->consume($envelope);
            }
        }

        $this->assertSame(['default-app-other', 'default-app-other'], array_column($this->checkIns, 'slug'));
    }

    public function testRedispatchKeepsTheIntervalAndSerializerOptionsWithoutBuildingASchedule(): void
    {
        $calls = 0;
        $queued = $this->receiveRedispatchMessage($calls);
        $message = $queued->getMessage();
        if ($message instanceof RedispatchMessage) {
            $queued = $message->envelope;
            $this->assertInstanceOf(Envelope::class, $queued);
        }

        $send = new SendMessageToTransportsEvent($queued, []);
        $this->dispatcher->dispatch($send);
        $envelope = $send->getEnvelope()->with(new SerializerStamp(['groups' => ['report']]));
        $serializer = new PhpSerializer();
        $queued = $serializer->decode($serializer->encode($envelope));
        $this->assertCount(1, $queued->all(MonitorConfigStamp::class));
        $this->assertCount(1, $queued->all(SerializerStamp::class));
        $options = $queued->last(SerializerStamp::class);
        $this->assertNotNull($options);
        $this->assertSame(['report'], $options->getContext()['groups']);
        $this->assertSame([], $this->checkIns);
        $this->assertSame(0, $calls);

        $this->setListener(new SchedulerListener($this->hub));
        $this->consume($queued, new \RuntimeException(), 'async');
        $this->consume($queued->with(new RedeliveryStamp(1)), null, 'async');

        $this->assertSame(0, $calls);
        $this->assertSame([CheckInStatus::inProgress(), CheckInStatus::error(), CheckInStatus::inProgress(), CheckInStatus::ok()], array_column($this->checkIns, 'status'));
        $config = $this->checkIns[0]['monitor_config'];
        $this->assertNotNull($config);
        $this->assertSame(['type' => 'interval', 'value' => 1, 'unit' => 'hour'], $config->getSchedule()->toArray());

        $this->setListener(new SchedulerListener($this->hub, null, [SendDailyReportMessage::class]));
        $this->consume($queued, null, 'async');
        $this->assertCount(4, $this->checkIns);
    }

    public function testRetryOfFailedForwardingKeepsTheConfigOnTheInnerEnvelope(): void
    {
        if (class_exists('Symfony\Component\Messenger\Stamp\RedispatchStamp')) {
            $this->markTestSkipped('Symfony 8.2 forwards the envelope directly.');
        }

        $calls = 0;
        $received = $this->receiveRedispatchMessage($calls);

        // A failed send queues the outer RedispatchMessage. A fresh worker retries the send.
        $serializer = new PhpSerializer();
        $failed = $serializer->decode($serializer->encode($received));
        $this->setListener(new SchedulerListener($this->hub, $this->createSendersLocator()));
        $this->dispatcher->dispatch(new WorkerMessageReceivedEvent($failed, 'failed'));
        $wrapper = $failed->getMessage();
        $this->assertInstanceOf(RedispatchMessage::class, $wrapper);
        $this->assertInstanceOf(Envelope::class, $wrapper->envelope);
        $send = new SendMessageToTransportsEvent($wrapper->envelope, []);
        $this->dispatcher->dispatch($send);

        $this->assertSame([], $this->checkIns);
        $this->setListener(new SchedulerListener($this->hub));
        $this->consume($serializer->decode($serializer->encode($send->getEnvelope())), null, 'async');
        $this->assertSame(0, $calls);
        $this->assertSame([CheckInStatus::inProgress(), CheckInStatus::ok()], array_column($this->checkIns, 'status'));
    }

    public function testInProcessRetryOfRedispatchSendKeepsTheConfigWithoutDuplicatingStamp(): void
    {
        if (class_exists('Symfony\Component\Messenger\Stamp\RedispatchStamp')) {
            $this->markTestSkipped('Symfony 8.2 forwards the envelope directly.');
        }

        $calls = 0;
        $received = $this->receiveRedispatchMessage($calls);
        $wrapper = $received->getMessage();
        $this->assertInstanceOf(RedispatchMessage::class, $wrapper);
        $this->assertInstanceOf(Envelope::class, $wrapper->envelope);

        $firstSend = new SendMessageToTransportsEvent($wrapper->envelope, []);
        $this->dispatcher->dispatch($firstSend);
        $secondSend = new SendMessageToTransportsEvent($wrapper->envelope, []);
        $this->dispatcher->dispatch($secondSend);
        $thirdSend = new SendMessageToTransportsEvent($secondSend->getEnvelope(), []);
        $this->dispatcher->dispatch($thirdSend);

        $this->assertCount(1, $secondSend->getEnvelope()->all(MonitorConfigStamp::class));
        $this->assertCount(1, $thirdSend->getEnvelope()->all(MonitorConfigStamp::class));
        $this->assertSame(0, $calls);
    }

    public function testDirectScheduledMessageRetriedFromFailureTransportKeepsTheConfig(): void
    {
        $calls = 0;
        $this->scheduleProvider = $this->createScheduleProvider($calls);
        $this->schedule->add(RecurringMessage::every('1 hour', new SendDailyReportMessage(), '2026-01-01 00:00 UTC'));
        $transport = new SchedulerTransport(new MessageGenerator($this->schedule, 'default', new MockClock()));
        $receivers = new ServiceLocator(['scheduler_default' => static function () use ($transport): SchedulerTransport { return $transport; }]);
        $this->setListener(new SchedulerListener($this->hub, $this->createSendersLocator(), [], $receivers));

        $received = new WorkerMessageReceivedEvent($this->getScheduledEnvelope(), 'scheduler_default');
        $this->dispatcher->dispatch($received);
        $failedEnvelope = $received->getEnvelope();
        $this->dispatcher->dispatch(new WorkerMessageFailedEvent($failedEnvelope, 'scheduler_default', new \RuntimeException()));

        $serializer = new PhpSerializer();
        $queued = $serializer->decode($serializer->encode($failedEnvelope->with(
            new SentToFailureTransportStamp('scheduler_default'),
            new RedeliveryStamp(1)
        )));

        $this->setListener(new SchedulerListener($this->hub));
        $this->consume($queued, null, 'failed');

        $this->assertSame(0, $calls);
        $this->assertSame([
            CheckInStatus::inProgress(),
            CheckInStatus::error(),
            CheckInStatus::inProgress(),
            CheckInStatus::ok(),
        ], array_column($this->checkIns, 'status'));
        $config = $this->checkIns[2]['monitor_config'];
        $this->assertNotNull($config);
        $this->assertSame(['type' => 'interval', 'value' => 1, 'unit' => 'hour'], $config->getSchedule()->toArray());
    }

    /**
     * @dataProvider monitorConfigStampDataProvider
     *
     * @param array<string, int|string|null>                                                        $config
     * @param array{type: string, value: int|string, unit: string|null, timezone: string|null}|null $expected
     */
    public function testMonitorConfigStampToMonitorConfig(array $config, string $id, string $slug, ?array $expected): void
    {
        $stamp = new MonitorConfigStamp($config);
        $monitorConfig = $stamp->toMonitorConfig($id, $slug);

        if (null === $expected) {
            $this->assertNull($monitorConfig);

            return;
        }

        $this->assertNotNull($monitorConfig);
        $schedule = $monitorConfig->getSchedule();
        $this->assertSame($expected['type'], $schedule->getType());
        $this->assertSame($expected['value'], $schedule->getValue());
        $this->assertSame($expected['unit'], null !== $schedule->getUnit() ? (string) $schedule->getUnit() : null);
        $this->assertSame($expected['timezone'], $monitorConfig->getTimezone());
    }

    /**
     * @return iterable<string, array{array<string, int|string|null>, string, string, array{type: string, value: int|string, unit: string|null, timezone: string|null}|null}>
     */
    public function monitorConfigStampDataProvider(): iterable
    {
        yield 'crontab with timezone' => [
            ['type' => 'crontab', 'value' => '0 * * * *', 'timezone' => 'Europe/Vienna', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'report',
            ['type' => 'crontab', 'value' => '0 * * * *', 'unit' => null, 'timezone' => 'Europe/Vienna'],
        ];
        yield 'crontab without timezone' => [
            ['type' => 'crontab', 'value' => '0 * * * *', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'report',
            ['type' => 'crontab', 'value' => '0 * * * *', 'unit' => null, 'timezone' => null],
        ];
        yield 'crontab with empty string timezone from xml' => [
            ['type' => 'crontab', 'value' => '0 * * * *', 'timezone' => '', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'report',
            ['type' => 'crontab', 'value' => '0 * * * *', 'unit' => null, 'timezone' => null],
        ];
        yield 'crontab with empty expression' => [
            ['type' => 'crontab', 'value' => '', 'timezone' => 'UTC', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'report',
            null,
        ];
        yield 'crontab with non-string value' => [
            ['type' => 'crontab', 'value' => 1, 'timezone' => 'UTC', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'report',
            null,
        ];
        yield 'interval minute' => [
            ['type' => 'interval', 'value' => 5, 'unit' => 'minute', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'report',
            ['type' => 'interval', 'value' => 5, 'unit' => 'minute', 'timezone' => null],
        ];
        yield 'interval stringified int from xml' => [
            ['type' => 'interval', 'value' => '1', 'unit' => 'hour', 'timezone' => '', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'report',
            ['type' => 'interval', 'value' => 1, 'unit' => 'hour', 'timezone' => null],
        ];
        yield 'interval day' => [
            ['type' => 'interval', 'value' => 2, 'unit' => 'day', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'report',
            ['type' => 'interval', 'value' => 2, 'unit' => 'day', 'timezone' => null],
        ];
        yield 'interval week' => [
            ['type' => 'interval', 'value' => 3, 'unit' => 'week', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'report',
            ['type' => 'interval', 'value' => 3, 'unit' => 'week', 'timezone' => null],
        ];
        yield 'interval zero value' => [
            ['type' => 'interval', 'value' => 0, 'unit' => 'hour', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'report',
            null,
        ];
        yield 'interval negative string value' => [
            ['type' => 'interval', 'value' => '-1', 'unit' => 'hour', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'report',
            null,
        ];
        yield 'interval non-integer value' => [
            ['type' => 'interval', 'value' => '1.5', 'unit' => 'hour', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'report',
            null,
        ];
        yield 'interval unsupported unit' => [
            ['type' => 'interval', 'value' => 1, 'unit' => 'month', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'report',
            null,
        ];
        yield 'unknown schedule type' => [
            ['type' => 'unknown', 'value' => 1, 'unit' => 'hour', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'report',
            null,
        ];
        yield 'mismatched id' => [
            ['type' => 'interval', 'value' => 1, 'unit' => 'hour', 'id' => 'abc123', 'slug' => 'report'],
            'different',
            'report',
            null,
        ];
        yield 'mismatched slug' => [
            ['type' => 'interval', 'value' => 1, 'unit' => 'hour', 'id' => 'abc123', 'slug' => 'report'],
            'abc123',
            'different',
            null,
        ];
    }

    public function testMonitorConfigStampSurvivesSymfonySerialization(): void
    {
        if (!class_exists(\Symfony\Component\Serializer\Serializer::class)) {
            $this->markTestSkipped('This test requires the "symfony/serializer" Composer package.');
        }

        $cases = [
            [['type' => 'interval', 'value' => 1, 'unit' => 'hour'], null],
            [['type' => 'crontab', 'value' => '0 * * * *', 'timezone' => 'Europe/Vienna'], 'Europe/Vienna'],
            [['type' => 'crontab', 'value' => '0 * * * *', 'timezone' => null], null],
        ];

        foreach ($cases as [$schedule, $expectedTimezone]) {
            $stamp = new MonitorConfigStamp($schedule + ['id' => 'abc123', 'slug' => 'report']);
            $envelope = new Envelope(new SendDailyReportMessage(), [$stamp]);

            foreach (['json', 'xml'] as $format) {
                $serializer = new Serializer(null, $format);
                $decoded = $serializer->decode($serializer->encode($envelope))->last(MonitorConfigStamp::class);
                $this->assertNotNull($decoded);
                $config = $decoded->toMonitorConfig('abc123', 'report');
                $this->assertNotNull($config);
                $this->assertSame($schedule['type'], $config->getSchedule()->getType());
                $this->assertSame($schedule['value'], $config->getSchedule()->getValue());
                $this->assertSame($expectedTimezone, $config->getTimezone());
                $this->assertNull($decoded->toMonitorConfig('different', 'report'));
                $this->assertNull($decoded->toMonitorConfig('abc123', 'different'));
            }
        }
    }

    public function testOldQueuedMessagesAndRetriesDoNotBuildASchedule(): void
    {
        $calls = 0;
        $this->scheduleProvider = $this->createScheduleProvider($calls);
        $message = new SendDailyReportMessage();
        $removed = RecurringMessage::every('1 minute', $message);
        $queued = new Envelope($message, [new ScheduledStamp($this->createContext($removed))]);

        $this->consume($queued, new \RuntimeException(), 'async');
        $this->consume($queued->with(new RedeliveryStamp(1)), null, 'async');

        $this->assertSame(0, $calls);
        $this->assertSame([], $this->checkIns);
    }

    public function testMessageMissingFromTheScheduleIsNotReported(): void
    {
        $recurringMessage = RecurringMessage::cron('0 * * * *', new SendDailyReportMessage());

        $this->consume(new Envelope(new SendDailyReportMessage(), [new ScheduledStamp($this->createContext($recurringMessage))]));

        $this->assertSame([], $this->checkIns);
    }

    public function testClosingCheckInSharesTraceIdWithOpeningCheckInAndErrorWhenContextIsIsolated(): void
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

        $client = ClientBuilder::create([
            'dsn' => 'https://public@example.invalid/1',
            'default_integrations' => false,
        ])->setTransport($transport)->getClient();

        SentrySdk::init()->bindClient($client);
        $globalHub = SentrySdk::getCurrentHub();
        $globalTraceId = null;
        $globalHub->configureScope(static function (Scope $scope) use (&$globalTraceId): void {
            $globalTraceId = (string) $scope->getPropagationContext()->getTraceId();
        });

        $container = new ContainerBuilder();
        (new YamlFileLoader($container, new FileLocator(__DIR__ . '/../../src/Resources/config')))->load('services.yaml');

        $hub = HubAdapter::getInstance();
        $messengerListener = new MessengerListener($hub, true, false, true);

        foreach ($container->getDefinition(MessengerListener::class)->getTag('kernel.event_listener') as $tag) {
            if (!\is_string($tag['event'] ?? null) || !\is_string($tag['method'] ?? null)) {
                continue;
            }

            /** @var callable $callable */
            $callable = [$messengerListener, $tag['method']];
            $this->dispatcher->addListener($tag['event'], $callable, \is_int($tag['priority'] ?? null) ? $tag['priority'] : 0);
        }

        $this->setListener(new SchedulerListener($hub));
        $this->schedule->add(RecurringMessage::cron('0 * * * *', new SendDailyReportMessage(), 'UTC'));

        try {
            $this->assertTrue($this->consume($this->getScheduledEnvelope()));
            $this->assertSame($globalHub, SentrySdk::getCurrentHub());

            $this->assertTrue($this->consume($this->getScheduledEnvelope(), new \RuntimeException('boom')));
            $this->assertSame($globalHub, SentrySdk::getCurrentHub());
        } finally {
            SentrySdk::endContext();
        }

        // First run: in_progress + ok check-ins
        // Second run: in_progress + error check-ins + captured exception event
        $capturedEvents = $transport->events;
        $this->assertCount(5, $capturedEvents);

        $firstOpen = $capturedEvents[0];
        $firstClose = $capturedEvents[1];
        $firstTraceId = $firstOpen->getContexts()['trace']['trace_id'] ?? null;

        $this->assertNotNull($firstTraceId);
        $this->assertNotSame($globalTraceId, $firstTraceId);
        $this->assertSame($firstTraceId, $firstClose->getContexts()['trace']['trace_id'] ?? null);

        $secondOpen = $capturedEvents[2];
        $secondTraceId = $secondOpen->getContexts()['trace']['trace_id'] ?? null;

        $this->assertNotNull($secondTraceId);
        $this->assertNotSame($globalTraceId, $secondTraceId);
        $this->assertNotSame($firstTraceId, $secondTraceId);

        foreach ([$capturedEvents[3], $capturedEvents[4]] as $followUpEvent) {
            $this->assertSame($secondTraceId, $followUpEvent->getContexts()['trace']['trace_id'] ?? null);
        }
    }

    private function receiveRedispatchMessage(int &$calls): Envelope
    {
        $this->scheduleProvider = $this->createScheduleProvider($calls);
        $message = new RedispatchMessage(new SendDailyReportMessage(), 'async');
        $this->schedule->add(RecurringMessage::every('1 hour', $message, '2026-01-01 00:00 UTC'));
        $transport = new SchedulerTransport(new MessageGenerator($this->schedule, 'default', new MockClock()));
        $receivers = new ServiceLocator(['scheduler_default' => static function () use ($transport): SchedulerTransport { return $transport; }]);
        $this->setListener(new SchedulerListener($this->hub, $this->createSendersLocator(), [], $receivers));
        $received = new WorkerMessageReceivedEvent($this->getScheduledEnvelope(), 'scheduler_default');
        $this->dispatcher->dispatch($received);

        return $received->getEnvelope();
    }

    /**
     * Returns a provider that builds a new schedule on every call, like one that reads it from a config.
     */
    private function createScheduleProvider(int &$calls): ScheduleProviderInterface
    {
        return new class(function () use (&$calls): Schedule {
            // Symfony 8.2+ also gets the schedule for every event, so only the listener's calls are counted
            if (\in_array(SchedulerListener::class, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true)) {
                ++$calls;
            }

            return clone $this->schedule;
        }) implements ScheduleProviderInterface {
            /**
             * @var \Closure(): Schedule
             */
            private $getSchedule;

            /**
             * @param \Closure(): Schedule $getSchedule
             */
            public function __construct(\Closure $getSchedule)
            {
                $this->getSchedule = $getSchedule;
            }

            public function getSchedule(): Schedule
            {
                return ($this->getSchedule)();
            }
        };
    }

    private function setListener(SchedulerListener $listener): void
    {
        if (null !== $this->listener) {
            $this->dispatcher->removeListener(PreRunEvent::class, [$this->listener, 'handlePreRunEvent']);
            $this->dispatcher->removeListener(WorkerMessageReceivedEvent::class, [$this->listener, 'handleWorkerMessageReceivedEvent']);
            $this->dispatcher->removeListener(SendMessageToTransportsEvent::class, [$this->listener, 'handleSendMessageToTransportsEvent']);
            $this->dispatcher->removeListener(PostRunEvent::class, [$this->listener, 'handlePostRunEvent']);
            $this->dispatcher->removeListener(FailureEvent::class, [$this->listener, 'handleFailureEvent']);
        }

        // The same priorities as in services.yaml
        $this->listener = $listener;
        $this->dispatcher->addListener(PreRunEvent::class, [$listener, 'handlePreRunEvent']);
        $this->dispatcher->addListener(WorkerMessageReceivedEvent::class, [$listener, 'handleWorkerMessageReceivedEvent'], -1024);
        $this->dispatcher->addListener(SendMessageToTransportsEvent::class, [$listener, 'handleSendMessageToTransportsEvent']);
        $this->dispatcher->addListener(PostRunEvent::class, [$listener, 'handlePostRunEvent']);
        $this->dispatcher->addListener(FailureEvent::class, [$listener, 'handleFailureEvent']);
    }

    /**
     * Dispatches the events of a worker that consumes the envelope, and returns whether it handled it.
     */
    private function consume(Envelope $envelope, ?\Throwable $failure = null, string $receiverName = 'scheduler_default'): bool
    {
        $event = new WorkerMessageReceivedEvent($envelope, $receiverName);
        $this->dispatcher->dispatch($event);

        if (!$event->shouldHandle()) {
            return false;
        }

        $this->dispatcher->dispatch(null === $failure ? new WorkerMessageHandledEvent($envelope, $receiverName) : new WorkerMessageFailedEvent($envelope, $receiverName, $failure));

        return true;
    }

    private function getScheduledEnvelope(bool $useMessengerRouting = false, string $scheduleName = 'default'): Envelope
    {
        $envelopes = $this->getScheduledEnvelopes($useMessengerRouting, $scheduleName);
        $this->assertCount(1, $envelopes);

        return $envelopes[0];
    }

    /**
     * Returns the envelopes that the scheduler transport yields for the first hour of 2026.
     *
     * @return list<Envelope>
     */
    private function getScheduledEnvelopes(bool $useMessengerRouting = false, string $scheduleName = 'default'): array
    {
        $this->skipCronBeforeCronExpression330();
        $clock = new MockClock('2025-12-31 23:59:30', 'UTC');
        // The $useMessengerRouting argument exists since Symfony 8.2, and older versions ignore it
        $transport = (new \ReflectionClass(SchedulerTransport::class))->newInstance(new MessageGenerator($this->schedule, $scheduleName, $clock), $useMessengerRouting);

        foreach ($transport->get() as $envelope) {
            $this->fail('The schedule starts with no runs.');
        }

        $clock->sleep(3570);

        return iterator_to_array($transport->get(), false);
    }

    /**
     * @param array<string, string[]> $routes
     */
    private function createSendersLocator(array $routes = []): SendersLocator
    {
        return new SendersLocator($routes, new ServiceLocator([
            'async' => static function (): InMemoryTransport { return new InMemoryTransport(); },
            'sync' => static function (): SyncTransport { return new SyncTransport(new MessageBus()); },
        ]));
    }

    /**
     * Starts the first runs of a daily message from the given time in Europe/Vienna.
     *
     * @return list<string|null> The crontab of each run, or null when it isn't monitored
     */
    private function runCalendarInterval(string $from, bool $withJitter = false): array
    {
        $trigger = new PeriodicalTrigger('1 day', new \DateTimeImmutable($from, new \DateTimeZone('Europe/Vienna')));
        $message = new SendDailyReportMessage();
        $recurringMessage = RecurringMessage::trigger($withJitter ? new JitterTrigger($trigger, 60) : $trigger, $message);
        $this->schedule->add($recurringMessage);
        $crontabs = [];
        $run = new \DateTimeImmutable($from, new \DateTimeZone('Europe/Vienna'));

        for ($i = 0; $i < 4; ++$i) {
            $run = $trigger->getNextRunDate($run);
            $this->assertNotNull($run);
            $started = \count($this->checkIns);

            $context = new MessageContext('default', $recurringMessage->getId(), $trigger, $run);
            $this->dispatcher->dispatch(new WorkerMessageReceivedEvent(new Envelope($message, [new ScheduledStamp($context)]), 'scheduler_default'));

            $monitorConfig = $this->checkIns[$started]['monitor_config'] ?? null;
            $crontabs[] = null !== $monitorConfig ? (string) $monitorConfig->getSchedule()->getValue() : null;
        }

        return $crontabs;
    }

    /**
     * Starts the runs of the recurring message, at its first run of 2026 unless a context is given.
     */
    private function runPreRunEvents(RecurringMessage $recurringMessage, ?MessageContext $context = null): void
    {
        $this->schedule->add($recurringMessage);
        $this->skipCronBeforeCronExpression330();
        $context = $context ?? $this->createContext($recurringMessage);

        foreach ($recurringMessage->getMessages($context) as $message) {
            $this->dispatcher->dispatch(new WorkerMessageReceivedEvent(Envelope::wrap($message, [new ScheduledStamp($context)]), 'scheduler_default'));
        }
    }

    private function skipCronBeforeCronExpression330(): void
    {
        foreach ($this->schedule->getRecurringMessages() as $recurringMessage) {
            $trigger = $recurringMessage->getTrigger();
            $trigger = $trigger instanceof AbstractDecoratedTrigger ? $trigger->inner() : $trigger;

            if ($trigger instanceof CronExpressionTrigger && !self::isCronMonitored()) {
                $this->markTestSkipped('Cron expressions aren\'t monitored before dragonmantank/cron-expression 3.3.0.');
            }
        }
    }

    private static function isCronMonitored(): bool
    {
        return version_compare((string) InstalledVersions::getVersion('dragonmantank/cron-expression'), '3.3.0', '>=');
    }

    private function createContext(RecurringMessage $recurringMessage): MessageContext
    {
        $trigger = $recurringMessage->getTrigger();
        $triggeredAt = $trigger->getNextRunDate(new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')));
        $this->assertNotNull($triggeredAt);

        return new MessageContext('default', $recurringMessage->getId(), $trigger, $triggeredAt, $trigger->getNextRunDate($triggeredAt));
    }
}
