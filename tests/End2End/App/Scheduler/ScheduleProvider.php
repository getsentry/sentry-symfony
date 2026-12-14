<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\End2End\App\Scheduler;

use Sentry\SentryBundle\Scheduler\SentryMonitorStamp;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class ScheduleProvider implements ScheduleProviderInterface
{
    /**
     * @var list<string>
     */
    public static $callbacks = [];

    /**
     * @var string
     */
    private $name;

    /**
     * @var EventDispatcherInterface
     */
    private $dispatcher;

    public function __construct(string $name, EventDispatcherInterface $dispatcher)
    {
        $this->name = $name;
        $this->dispatcher = $dispatcher;
    }

    public function getSchedule(): Schedule
    {
        // Replay all four runs of the bounded schedule or the latest run of each minute-based cron job.
        $lastRun = new \DateTimeImmutable('bounded' === $this->name ? '2025-12-31 23:59 UTC' : '-1 minute');
        $state = new ArrayAdapter();
        $state->get('scheduler_checkpoint_' . $this->name, static function () use ($lastRun): array {
            return [$lastRun, -1, $lastRun];
        });

        // Symfony 8.2+ keeps callbacks on the schedule instead of the shared dispatcher.
        $schedule = method_exists(Schedule::class, 'getEventDispatcher') ? new Schedule() : new Schedule($this->dispatcher);
        $schedule->stateful($state);

        if ('command' === $this->name) {
            return $schedule->add(RecurringMessage::cron('* * * * *', new RunCommandMessage('main-command private-id --api-key=secret')));
        }

        if ('unknown_transport' === $this->name) {
            return $schedule->add(RecurringMessage::cron('* * * * *', new RedispatchMessage(new ScheduledMessage(), 'unknown')));
        }

        if ('cancelled' === $this->name) {
            return $schedule
                ->add(RecurringMessage::cron('* * * * *', new ScheduledMessage()))
                ->before(static function (PreRunEvent $event): void {
                    $event->shouldCancel(true);
                });
        }

        $schedule
            ->before(static function (): void {
                self::$callbacks[] = 'before';
            })
            ->after(static function (): void {
                self::$callbacks[] = 'after';
            })
            ->onFailure(static function (): void {
                self::$callbacks[] = 'onFailure';
            });

        if ('bounded' === $this->name) {
            return $schedule->add(RecurringMessage::every('5 minutes', new ScheduledMessage(), '2026-01-01 00:00 UTC', '2026-01-01 00:20 UTC'));
        }

        if ('excluded_command' === $this->name) {
            return $schedule->add(RecurringMessage::cron('* * * * *', new RunCommandMessage("'help'\tlist")));
        }

        if ('redispatch' === $this->name) {
            $envelope = new Envelope(new ScheduledMessage(), [new SentryMonitorStamp('async--report')]);

            return $schedule->add(RecurringMessage::cron('* * * * *', new RedispatchMessage($envelope, 'async')));
        }

        return $schedule->add(
            RecurringMessage::cron('* * * * *', new ScheduledMessage()),
            RecurringMessage::cron('* * * * *', new FailingScheduledMessage())
        );
    }
}
