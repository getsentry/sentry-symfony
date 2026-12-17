<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\End2End;

use Composer\InstalledVersions;
use Sentry\CheckInStatus;
use Sentry\EventType;
use Sentry\SentryBundle\Tests\End2End\App\KernelWithScheduler;
use Sentry\SentryBundle\Tests\End2End\App\Messenger\StaticInMemoryTransport;
use Sentry\SentryBundle\Tests\End2End\App\Scheduler\ScheduleProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Scheduler\Event\PreRunEvent;

/**
 * @runTestsInSeparateProcesses
 */
final class SchedulerEnd2EndTest extends KernelTestCase
{
    protected static function getKernelClass(): string
    {
        return KernelWithScheduler::class;
    }

    protected function setUp(): void
    {
        if (!class_exists(PreRunEvent::class)) {
            $this->markTestSkipped('This test requires the "symfony/scheduler" Composer package (6.4 or newer) to be installed.');
        }

        // The schedules of this app use cron expressions
        if (version_compare((string) InstalledVersions::getVersion('dragonmantank/cron-expression'), '3.3.0', '<')) {
            $this->markTestSkipped('Cron expressions aren\'t monitored before dragonmantank/cron-expression 3.3.0.');
        }

        StubTransport::$events = [];
        StaticInMemoryTransport::reset();
        ScheduleProvider::$callbacks = [];
    }

    public function testScheduledMessagesSendCheckIns(): void
    {
        $this->consume(2, 'scheduler_default');

        $checkIns = $this->getCheckIns();

        $this->assertSame([
            CheckInStatus::inProgress(),
            CheckInStatus::ok(),
            CheckInStatus::inProgress(),
            CheckInStatus::error(),
        ], array_column($checkIns, 'status'));

        $this->assertSame('default-scheduled-message', $checkIns[0]['slug']);
        $this->assertSame('default-failing-scheduled-message', $checkIns[2]['slug']);
        $this->assertSame($checkIns[0]['slug'], $checkIns[1]['slug']);
        $this->assertSame($checkIns[2]['slug'], $checkIns[3]['slug']);
        $this->assertSame($checkIns[0]['id'], $checkIns[1]['id']);
        $this->assertSame($checkIns[2]['id'], $checkIns[3]['id']);
        $this->assertSame(['type' => 'crontab', 'value' => '* * * * *', 'unit' => ''], $checkIns[0]['schedule']);
        $this->assertNull($checkIns[1]['schedule']);
        $this->assertSame(['type' => 'crontab', 'value' => '* * * * *', 'unit' => ''], $checkIns[2]['schedule']);
        $this->assertNull($checkIns[3]['schedule']);
    }

    public function testBoundedScheduleRunsWithoutCheckIns(): void
    {
        $this->consume(4, 'scheduler_bounded');

        $this->assertSame(['before', 'after', 'before', 'after', 'before', 'after', 'before', 'after'], ScheduleProvider::$callbacks);
        $this->assertSame([], $this->getCheckIns());
    }

    public function testCommandCheckInsOmitArgumentsAndOptions(): void
    {
        $this->consume(1, 'scheduler_command');

        $checkIns = $this->getCheckIns();

        $this->assertSame([CheckInStatus::inProgress(), CheckInStatus::error()], array_column($checkIns, 'status'));
        $this->assertSame(['command-main-command', 'command-main-command'], array_column($checkIns, 'slug'));
    }

    public function testQuotedCommandExcludedByNamePatternRunsWithoutCheckIns(): void
    {
        $this->consume(1, 'scheduler_excluded_command');

        $this->assertSame(['before', 'after'], ScheduleProvider::$callbacks);
        $this->assertSame([], $this->getCheckIns());
    }

    public function testMonitoringDoesNotDuplicateScheduleCallbacks(): void
    {
        $this->consume(2, 'scheduler_default');

        $this->assertSame(['before', 'after', 'before', 'onFailure'], ScheduleProvider::$callbacks);
    }

    public function testCallbacksRunOncePerDeliveryWhenTheSameWorkerConsumesBothTransports(): void
    {
        $this->consume(2, 'scheduler_redispatch', 'async');

        $this->assertSame(['before', 'after', 'before', 'after'], ScheduleProvider::$callbacks);
        $this->assertSame([CheckInStatus::inProgress(), CheckInStatus::ok()], array_column($this->getCheckIns(), 'status'));
    }

    public function testAsyncDeliveryBeforeTheFirstSchedulerRunDoesNotRegisterCallbacks(): void
    {
        $this->consume(1, 'scheduler_redispatch');
        ScheduleProvider::$callbacks = [];

        $this->consume(3, 'async', 'scheduler_redispatch');

        // Symfony 8.2 also dispatches the first async delivery to the schedule's own listeners.
        $expected = class_exists('Symfony\Component\Scheduler\Trigger\SerializedTrigger') ? ['before', 'after'] : [];
        $this->assertSame(array_merge($expected, ['before', 'after', 'before', 'after']), ScheduleProvider::$callbacks);
        $this->assertCount(4, $this->getCheckIns());
    }

    public function testRedispatchedMessageIsMonitoredWhenConsumed(): void
    {
        $this->consume(1, 'scheduler_redispatch');

        $this->assertSame([], $this->getCheckIns());

        ScheduleProvider::$callbacks = [];
        $this->consume(1, 'async');
        $this->assertSame(class_exists('Symfony\Component\Scheduler\Trigger\SerializedTrigger') ? ['before', 'after'] : [], ScheduleProvider::$callbacks);

        $checkIns = $this->getCheckIns();

        $this->assertSame([CheckInStatus::inProgress(), CheckInStatus::ok()], array_column($checkIns, 'status'));
        $this->assertSame(['async-report', 'async-report'], array_column($checkIns, 'slug'));
    }

    public function testMessageForAnUnknownTransportDoesNotStopTheWorker(): void
    {
        $this->consume(1, 'scheduler_unknown_transport');

        $this->assertSame([], $this->getCheckIns());
    }

    public function testRunCancelledByTheScheduleIsNotReported(): void
    {
        $this->consume(1, 'scheduler_cancelled');

        $this->assertSame([], $this->getCheckIns());
    }

    private function consume(int $limit, string ...$receivers): void
    {
        $application = new Application(static::bootKernel());

        $commandTester = new CommandTester($application->find('messenger:consume'));
        $commandTester->execute([
            'receivers' => $receivers,
            '--limit' => $limit,
            '--time-limit' => 5,
        ]);

        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * @return list<array{id: string, slug: string, status: CheckInStatus, schedule: array<string, mixed>|null}>
     */
    private function getCheckIns(): array
    {
        $checkIns = [];

        foreach (StubTransport::$events as $event) {
            if (EventType::checkIn() !== $event->getType()) {
                continue;
            }

            $checkIn = $event->getCheckIn();
            $this->assertNotNull($checkIn);
            $monitorConfig = $checkIn->getMonitorConfig();

            $checkIns[] = [
                'id' => $checkIn->getId(),
                'slug' => $checkIn->getMonitorSlug(),
                'status' => $checkIn->getStatus(),
                'schedule' => null !== $monitorConfig ? $monitorConfig->getSchedule()->toArray() : null,
            ];
        }

        return $checkIns;
    }
}
