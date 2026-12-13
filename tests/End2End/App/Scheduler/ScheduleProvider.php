<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\End2End\App\Scheduler;

use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Messenger\RunCommandMessage;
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
        // Start from a minute ago, so the last run of the every minute schedules is due now
        $state = new ArrayAdapter();
        $state->get('scheduler_checkpoint_' . $this->name, static function (): array {
            $lastRun = new \DateTimeImmutable('-1 minute');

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

        if ('excluded_command' === $this->name) {
            return $schedule->add(RecurringMessage::cron('* * * * *', new RunCommandMessage("'help'\tlist")));
        }

        if ('redispatch' === $this->name) {
            return $schedule->add(RecurringMessage::cron('* * * * *', new RedispatchMessage(new ScheduledMessage(), 'async')));
        }

        return $schedule->add(
            RecurringMessage::cron('* * * * *', new ScheduledMessage()),
            RecurringMessage::cron('* * * * *', new FailingScheduledMessage())
        );
    }
}
