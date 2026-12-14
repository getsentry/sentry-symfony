<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\EventListener;

use Composer\InstalledVersions;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Sentry\CheckInStatus;
use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;
use Sentry\MonitorScheduleUnit;
use Sentry\SentryBundle\Scheduler\MonitorConfigStamp;
use Sentry\SentryBundle\Scheduler\SentryMonitorStamp;
use Sentry\State\HubInterface;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\Messenger\SchedulerTransport;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\Trigger\AbstractDecoratedTrigger;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;
use Symfony\Component\Scheduler\Trigger\JitterTrigger;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Symfony\Component\Scheduler\Trigger\StaticMessageProvider;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Sends cron check-ins for the recurring messages of the Symfony Scheduler.
 *
 * @internal
 */
final class SchedulerListener implements ResetInterface
{
    private const MAX_SLUG_LENGTH = 50;

    private const MAX_STARTED_CHECK_INS = 100;

    private const CRON_FIELD_MAXIMUMS = [59, 23, 31, 12, 7];

    // Sunday is left out because cron-expression counts it as 7 in ranges and cronsim as 0
    private const CRON_NAMES = [
        'JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6, 'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12,
        'MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4, 'FRI' => 5, 'SAT' => 6,
    ];

    // Symfony 8.2+ adds this stamp to the messages that a worker sends to their senders, if they have any, instead of handling them
    private const REDISPATCH_STAMP = 'Symfony\Component\Messenger\Stamp\RedispatchStamp';

    /**
     * @var HubInterface
     */
    private $hub;

    /**
     * @var SendersLocatorInterface|null
     */
    private $sendersLocator;

    /**
     * @var string[]
     */
    private $excludedMessages;

    /**
     * @var ContainerInterface|null
     */
    private $receiverLocator;

    /**
     * @var array<string, array{slug: string, check_in_id: string, monitor_config: MonitorConfig, started_at: float}>
     */
    private $checkIns = [];

    /**
     * @var PreRunEvent|null
     */
    private $preRunEvent;

    /**
     * The scheduler and its redispatched envelope share the same ScheduledStamp.
     *
     * @var \WeakMap<ScheduledStamp, MonitorConfigStamp>
     */
    private $redispatches;

    /**
     * Workers check every run, so remember which messages have been logged across service resets.
     *
     * @var array<string, true>
     */
    private $loggedMessages = [];

    /**
     * @param string[] $excludedMessages Message classes, commands, service calls or monitor slugs, or regular expressions wrapped in slashes
     */
    public function __construct(HubInterface $hub, ?SendersLocatorInterface $sendersLocator = null, array $excludedMessages = [], ?ContainerInterface $receiverLocator = null)
    {
        $this->hub = $hub;
        $this->sendersLocator = $sendersLocator;
        $this->excludedMessages = $excludedMessages;
        $this->receiverLocator = $receiverLocator;
        $this->redispatches = new \WeakMap();
    }

    /**
     * Keeps the run until the worker decides to handle the message, since later listeners can still cancel it.
     */
    public function handlePreRunEvent(PreRunEvent $event): void
    {
        $this->preRunEvent = $event;
    }

    /**
     * Sends the in-progress check-in of the run that the worker is about to handle.
     */
    public function handleWorkerMessageReceivedEvent(WorkerMessageReceivedEvent $event): void
    {
        $preRunEvent = $this->preRunEvent;
        $this->preRunEvent = null;
        $envelope = $event->getEnvelope();

        if (null === $preRunEvent || $preRunEvent->getMessage() !== $envelope->getMessage() || !$event->shouldHandle() || $preRunEvent->shouldCancel()) {
            return;
        }

        try {
            $schedule = $this->getSchedule($preRunEvent, $event->getReceiverName());
            $this->startCheckIn($preRunEvent, $event, $schedule);
        } catch (\Throwable $exception) {
            $this->logException($exception);
        }
    }

    /**
     * A RedispatchMessage sends its inner envelope, so add the config when Messenger sends it.
     */
    public function handleSendMessageToTransportsEvent(SendMessageToTransportsEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $stamp = $envelope->last(ScheduledStamp::class);

        if (null === $stamp || !isset($this->redispatches[$stamp])) {
            return;
        }

        $event->setEnvelope($envelope->withoutAll(MonitorConfigStamp::class)->with($this->redispatches[$stamp]));
    }

    public function handlePostRunEvent(PostRunEvent $event): void
    {
        $this->finishCheckIn($event->getMessageContext(), $event->getMessage(), CheckInStatus::ok());
    }

    public function handleFailureEvent(FailureEvent $event): void
    {
        $this->finishCheckIn($event->getMessageContext(), $event->getMessage(), CheckInStatus::error());
    }

    /**
     * Keeps the started check-ins, since batch handlers and concurrent workers finish runs after the services are reset.
     */
    public function reset(): void
    {
        $this->preRunEvent = null;
    }

    private function startCheckIn(PreRunEvent $event, WorkerMessageReceivedEvent $received, ?Schedule $schedule): void
    {
        $envelope = $received->getEnvelope();
        $message = $event->getMessage();
        $context = $event->getMessageContext();
        $slug = $this->getMonitorSlug($schedule, $context, $envelope);

        if (null === $slug) {
            return;
        }

        $id = $context->id;
        $configStamp = $envelope->last(MonitorConfigStamp::class);
        if (null !== $schedule) {
            $monitorConfig = $this->createMonitorConfig($schedule, $context, $slug);
        } else {
            $monitorConfig = null !== $configStamp ? $configStamp->toMonitorConfig($id, $slug) : null;
        }

        if (null === $monitorConfig) {
            return;
        }

        // A failure transport can receive a job that the scheduler originally handled itself.
        if (null !== $schedule && !$event->getSchedule() instanceof Schedule && $envelope->last(ScheduledStamp::class)) {
            $config = $monitorConfig->getSchedule()->toArray() + [
                'id' => $id,
                'slug' => $slug,
            ];
            if (null !== $monitorConfig->getTimezone()) {
                $config['timezone'] = $monitorConfig->getTimezone();
            }
            $configStamp = new MonitorConfigStamp($config);
            $received->addStamps($configStamp);
        }

        if ($this->prepareRedispatch($envelope, $configStamp)) {
            return;
        }

        $startedAt = microtime(true);
        $checkInId = $this->hub->captureCheckIn($slug, CheckInStatus::inProgress(), null, $monitorConfig);

        if (null === $checkInId) {
            return;
        }

        // Runs that never finish, like the ones of a worker that gets killed, would otherwise stay forever
        if (\count($this->checkIns) >= self::MAX_STARTED_CHECK_INS) {
            array_shift($this->checkIns);
        }

        $this->checkIns[$this->getKey($context, $message)] = [
            'slug' => $slug,
            'check_in_id' => $checkInId,
            'monitor_config' => $monitorConfig,
            'started_at' => $startedAt,
        ];
    }

    private function finishCheckIn(MessageContext $context, object $message, CheckInStatus $status): void
    {
        $key = $this->getKey($context, $message);

        if (!isset($this->checkIns[$key])) {
            return;
        }

        $checkIn = $this->checkIns[$key];
        unset($this->checkIns[$key]);

        try {
            $this->hub->captureCheckIn(
                $checkIn['slug'],
                $status,
                microtime(true) - $checkIn['started_at'],
                $checkIn['monitor_config'],
                $checkIn['check_in_id']
            );
        } catch (\Throwable $exception) {
            $this->logException($exception);
        }
    }

    /**
     * Only read an existing schedule. Calling the provider in an async worker would
     * register application callbacks on the shared dispatcher on Symfony <= 8.1.
     */
    private function getSchedule(PreRunEvent $event, string $receiverName): ?Schedule
    {
        $provider = $event->getSchedule();
        if ($provider instanceof Schedule) {
            return $provider;
        }

        if (null === $this->receiverLocator || !$this->receiverLocator->has($receiverName)) {
            return null;
        }

        $receiver = $this->receiverLocator->get($receiverName);
        if (!$receiver instanceof SchedulerTransport) {
            return null;
        }

        $generator = $receiver->getMessageGenerator();

        // Only Symfony's generator guarantees that getSchedule() reuses the active schedule.
        if (!class_exists(MessageGenerator::class) || !$generator instanceof MessageGenerator || !\is_callable([$generator, 'getSchedule'])) {
            return null;
        }

        return $generator->getSchedule();
    }

    private function getKey(MessageContext $context, object $message): string
    {
        return $context->name . '|' . $context->id . '|' . $context->triggeredAt->format('U.u') . '|' . spl_object_id($message);
    }

    /**
     * Returns null for triggers that Sentry can't express or would read
     * differently, so that their messages aren't monitored.
     */
    private function createMonitorConfig(Schedule $schedule, MessageContext $context, string $slug): ?MonitorConfig
    {
        $trigger = null;
        $jitterSeconds = 0;

        // The trigger of the context can't compute run dates once the message has crossed a transport
        foreach ($schedule->getRecurringMessages() as $recurringMessage) {
            if ($recurringMessage->getId() === $context->id) {
                $trigger = $recurringMessage->getTrigger();
            }
        }

        if ($trigger instanceof AbstractDecoratedTrigger) {
            foreach ($trigger->decorators() as $decorator) {
                // Other decorators, such as ExcludeTimeTrigger, skip runs that Sentry would expect
                if (!$decorator instanceof JitterTrigger || !preg_match('/ with 0-(\d+) second jitter$/', (string) $decorator, $matches)) {
                    $this->logSkippedSchedule($slug, 'Sentry doesn\'t support this trigger decorator.');

                    return null;
                }

                // Jitter delays runs, but no check-in margin is sent since it would overwrite the one set in Sentry
                $jitterSeconds += (int) $matches[1];
            }

            $trigger = $trigger->inner();
        }

        if ($trigger instanceof CronExpressionTrigger) {
            if (!self::isCronExpressionVersionSupported()) {
                $this->logSkippedSchedule($slug, 'Sentry requires dragonmantank/cron-expression 3.3.0 or later to monitor cron expressions.');

                return null;
            }

            $crontab = self::toCrontab((string) $trigger);

            if (null === $crontab) {
                $this->logSkippedSchedule($slug, 'Sentry can\'t reliably match their cron expression.');

                return null;
            }

            $nextRun = $trigger->getNextRunDate($context->triggeredAt);
            $timezone = null !== $nextRun ? self::toTimezone($nextRun) : null;

            if (null === $timezone) {
                $this->logSkippedSchedule($slug, 'Sentry can\'t determine a supported timezone for their cron expression.');

                return null;
            }

            return new MonitorConfig(MonitorSchedule::crontab($crontab), null, null, $timezone);
        }

        // Subclasses can compute other run dates
        if (null !== $trigger && PeriodicalTrigger::class === \get_class($trigger)) {
            $interval = self::getProperty($trigger, 'interval');

            // Only calendar intervals, such as "1 day", which keep the time of day across DST changes, are a \DateInterval
            if ($interval instanceof \DateInterval) {
                // Without a start, the trigger starts on its first run, which a worker that only consumes the message never makes
                $from = self::getProperty($trigger, 'from') ?? (0 === $jitterSeconds ? $context->triggeredAt : null);

                $config = $from instanceof \DateTimeImmutable ? self::createCalendarMonitorConfig($interval, $from, $context->triggeredAt, $jitterSeconds) : null;

                if (null === $config) {
                    $this->logSkippedSchedule($slug, 'Sentry can\'t express their calendar interval.');
                }

                return $config;
            }

            // Without the property, a calendar interval would look like a fixed one
            $seconds = property_exists(PeriodicalTrigger::class, 'interval') ? self::getFixedIntervalSeconds($trigger, $context->triggeredAt) : null;

            if (null === $seconds) {
                $this->logSkippedSchedule($slug, 'Sentry can\'t determine their interval.');

                return null;
            }

            if ($seconds < 60 || 0.0 !== fmod($seconds, 60)) {
                $this->logSkippedSchedule($slug, 'Sentry requires fixed intervals of one or more whole minutes.');

                return null;
            }

            $minutes = (int) ($seconds / 60);

            foreach ([[10080, MonitorScheduleUnit::week()], [1440, MonitorScheduleUnit::day()], [60, MonitorScheduleUnit::hour()]] as [$size, $unit]) {
                if (0 === $minutes % $size) {
                    return new MonitorConfig(MonitorSchedule::interval(intdiv($minutes, $size), $unit));
                }
            }

            return new MonitorConfig(MonitorSchedule::interval($minutes, MonitorScheduleUnit::minute()));
        }

        $this->logSkippedSchedule($slug, 'Sentry can\'t express their schedule.');

        return null;
    }

    /**
     * Returns null for calendar intervals that neither a crontab nor a fixed interval can express.
     */
    private static function createCalendarMonitorConfig(\DateInterval $interval, \DateTimeImmutable $from, \DateTimeImmutable $triggeredAt, int $jitterSeconds): ?MonitorConfig
    {
        $calendarInterval = self::getCalendarInterval($interval);
        $timezone = self::toTimezone($from);

        if (null === $calendarInterval || null === $timezone) {
            return null;
        }

        [$count, $unit] = $calendarInterval;

        $run = $triggeredAt->setTimezone($from->getTimezone());
        $delay = 0;

        if (0 !== $jitterSeconds) {
            $delay = (self::getSecondOfDay($run) - self::getSecondOfDay($from) + 86400) % 86400;
        }

        if ($delay > $jitterSeconds) {
            return null;
        }

        $run = $run->setTimestamp($run->getTimestamp() - $delay);

        if (!self::isOnTheStartDay($run, $from, $count, $unit)) {
            return null;
        }

        // A run that falls in a DST gap moves to a later time, and the runs after it keep that time.
        // A jittered run can't show that, so its time comes from the start.
        $timeOfDay = 0 === $jitterSeconds ? $run : $from;
        $time = (int) $timeOfDay->format('i') . ' ' . $timeOfDay->format('G');
        $day = (int) $from->format('j');
        $crontab = null;

        if ('day' === $unit && 1 === $count) {
            $crontab = $time . ' * * *';
        } elseif ('day' === $unit && 7 === $count) {
            $crontab = $time . ' * * ' . $from->format('w');
        } elseif ('month' === $unit && 0 === 12 % $count && $day <= 28) {
            $months = [];

            for ($month = (int) $from->format('n') % $count ?: $count; $month <= 12; $month += $count) {
                $months[] = $month;
            }

            $crontab = $time . ' ' . $day . ' ' . (1 === $count ? '*' : implode(',', $months)) . ' *';
        }

        if (null !== $crontab) {
            return new MonitorConfig(MonitorSchedule::crontab($crontab), null, null, $timezone);
        }

        // Without DST, the days are all as long as Sentry expects
        if ('day' === $unit && ('UTC' === $timezone || str_starts_with($timezone, 'Etc/'))) {
            $schedule = 0 === $count % 7 ? MonitorSchedule::interval(intdiv($count, 7), MonitorScheduleUnit::week()) : MonitorSchedule::interval($count, MonitorScheduleUnit::day());

            return new MonitorConfig($schedule);
        }

        return null;
    }

    /**
     * Whether the run falls on the start's weekday for weekly intervals, or on its day of the month for monthly ones.
     *
     * @param 'day'|'month' $unit
     */
    private static function isOnTheStartDay(\DateTimeImmutable $run, \DateTimeImmutable $from, int $count, string $unit): bool
    {
        if ('day' === $unit && 0 === $count % 7) {
            return $run->format('w') === $from->format('w');
        }

        if ('month' === $unit) {
            return $run->format('j') === $from->format('j');
        }

        return true;
    }

    private static function getSecondOfDay(\DateTimeImmutable $date): int
    {
        return 3600 * (int) $date->format('G') + 60 * (int) $date->format('i') + (int) $date->format('s');
    }

    /**
     * Returns the number of days or months the interval adds, or null when it adds anything else.
     *
     * @return array{int, 'day'|'month'}|null
     */
    private static function getCalendarInterval(\DateInterval $interval): ?array
    {
        $fields = (array) $interval;

        // Since PHP 8.2, intervals made from a string only keep that string
        if (!empty($fields['from_string'])) {
            if (!\is_string($fields['date_string'] ?? null) || !preg_match('/^\s*\+?([1-9]\d*)\s*(day|week|month|year)s?\s*$/i', $fields['date_string'], $matches)) {
                return null;
            }

            $count = (int) $matches[1];
            $unit = strtolower($matches[2]);

            return 'week' === $unit ? [7 * $count, 'day'] : ('year' === $unit ? [12 * $count, 'month'] : [$count, 'day' === $unit ? 'day' : 'month']);
        }

        // Before PHP 8.2, these hold relative parts such as "first day of" or "next monday"
        foreach (['weekday', 'weekday_behavior', 'first_last_day_of', 'special_type', 'special_amount', 'have_weekday_relative', 'have_special_relative'] as $key) {
            if (!empty($fields[$key])) {
                return null;
            }
        }

        $months = 12 * $interval->y + $interval->m;

        if (1 === $interval->invert || 0 !== $interval->h || 0 !== $interval->i || 0 !== $interval->s || 0.0 !== $interval->f || ($months > 0) === ($interval->d > 0)) {
            return null;
        }

        return $months > 0 ? [$months, 'month'] : [$interval->d, 'day'];
    }

    private static function hasEndDate(TriggerInterface $trigger): bool
    {
        if ($trigger instanceof AbstractDecoratedTrigger) {
            $trigger = $trigger->inner();
        }

        if (!$trigger instanceof PeriodicalTrigger) {
            return false;
        }

        // Symfony uses midnight on January 1, 3000 when no "until" date is supplied.
        $until = self::getProperty($trigger, 'until');

        return $until instanceof \DateTimeImmutable && $until != new \DateTimeImmutable('3000-01-01', $until->getTimezone());
    }

    /**
     * Measures the time between two runs on a copy, since getting a run date sets the start of a trigger that has none.
     */
    private static function getFixedIntervalSeconds(PeriodicalTrigger $trigger, \DateTimeImmutable $triggeredAt): ?float
    {
        $probe = clone $trigger;
        $first = $probe->getNextRunDate($triggeredAt);
        $second = null !== $first ? $probe->getNextRunDate($first) : null;

        if (null === $first || null === $second) {
            return null;
        }

        return ($second->getTimestamp() - $first->getTimestamp()) + ((int) $second->format('u') - (int) $first->format('u')) / 1000000;
    }

    /**
     * PeriodicalTrigger has no getters for the calendar interval or the individual start and end dates.
     *
     * @return mixed
     */
    private static function getProperty(PeriodicalTrigger $trigger, string $property)
    {
        try {
            return (new \ReflectionProperty(PeriodicalTrigger::class, $property))->getValue($trigger);
        } catch (\ReflectionException|\Error $exception) {
            return null;
        }
    }

    private static function toCrontab(string $expression): ?string
    {
        // cron-expression reads "?" as "*"
        $fields = preg_split('/\s+/', trim(str_replace('?', '*', $expression)));

        if (false === $fields || 5 !== \count($fields)) {
            return null;
        }

        // When both day fields are set, cron-expression runs on either day, but cronsim needs both if one starts with "*"
        if ('*' !== $fields[2] && '*' !== $fields[4] && ('*' === $fields[2][0] || '*' === $fields[4][0])) {
            return null;
        }

        foreach ($fields as $position => $field) {
            foreach (explode(',', $field) as $item) {
                if (!self::isCronItemSupported($position, $item)) {
                    return null;
                }
            }

            // cron-expression skips values of minute and hour lists that aren't in ascending order
            if ($position < 2 && str_contains($field, ',') && !self::isAscendingList($position, $field)) {
                return null;
            }
        }

        return implode(' ', $fields);
    }

    /**
     * Whether cron-expression is 3.3.0 or later, since older releases read more expressions, such as ones with "?", differently from cronsim.
     */
    private static function isCronExpressionVersionSupported(): bool
    {
        if (!class_exists(InstalledVersions::class) || !InstalledVersions::isInstalled('dragonmantank/cron-expression')) {
            return false;
        }

        $version = InstalledVersions::getVersion('dragonmantank/cron-expression');

        return null !== $version && version_compare($version, '3.3.0', '>=');
    }

    private static function isAscendingList(int $position, string $field): bool
    {
        $previous = -1;

        foreach (explode(',', $field) as $item) {
            // cron-expression releases order the minutes of lists with ranges or steps differently
            if (0 === $position && !ctype_digit($item)) {
                return false;
            }

            $step = 1;

            if (preg_match('/^(.+)\/(\d+)$/', $item, $matches)) {
                $item = $matches[1];
                $step = (int) $matches[2];
            }

            $bounds = '*' === $item ? [0, self::CRON_FIELD_MAXIMUMS[$position]] : array_map('intval', explode('-', $item));

            // range() throws when the step is longer than the range
            for ($value = $bounds[0], $end = $bounds[\count($bounds) - 1]; $value <= $end; $value += $step) {
                if ($value <= $previous) {
                    return false;
                }

                $previous = $value;
            }
        }

        return true;
    }

    /**
     * Whether cronsim, which Sentry uses, reads the item the same way as dragonmantank/cron-expression.
     */
    private static function isCronItemSupported(int $position, string $item): bool
    {
        if ((2 === $position && 'L' === $item) || (4 === $position && preg_match('/^(?:\d(?:L|#[1-5])|[a-z]{3}#[1-5])$/i', $item))) {
            return true;
        }

        $hasStep = false;

        // cron-expression wraps steps that reach the end of the field around to another value
        if (preg_match('/^(\*|\d+-\d+)\/(\d+)$/', $item, $matches)) {
            $item = $matches[1];
            $hasStep = true;

            if (0 === (int) $matches[2] || (int) $matches[2] >= self::CRON_FIELD_MAXIMUMS[$position]) {
                return false;
            }
        }

        if ('*' === $item || preg_match('/^(?:\d+|[a-z]{3})$/i', $item)) {
            return true;
        }

        if (!preg_match('/^(\d+|[a-z]{3})-(\d+|[a-z]{3})$/i', $item, $matches)) {
            return false;
        }

        $start = self::CRON_NAMES[strtoupper($matches[1])] ?? (is_numeric($matches[1]) ? (int) $matches[1] : null);
        $end = self::CRON_NAMES[strtoupper($matches[2])] ?? (is_numeric($matches[2]) ? (int) $matches[2] : null);

        if (null === $start || null === $end) {
            return false;
        }

        // cron-expression and cronsim read these ranges differently
        if ($hasStep && $start === $end) {
            return false;
        }

        if (4 === $position && (($start === $end && \in_array($start, [0, 7], true)) || ($hasStep && 0 === $start && 7 === $end))) {
            return false;
        }

        // cronsim rejects ranges that end before they start
        return $start <= $end;
    }

    /**
     * Sentry needs a timezone identifier, so whole-hour offsets become Etc/GMT zones.
     */
    private static function toTimezone(\DateTimeImmutable $date): ?string
    {
        $timezone = $date->getTimezone();

        if (false !== $timezone->getLocation()) {
            return $timezone->getName();
        }

        $offset = $date->getOffset();

        if (0 !== $offset % 3600) {
            return null;
        }

        $hours = intdiv($offset, 3600);

        return 0 === $hours ? 'UTC' : \sprintf('Etc/GMT%+d', -$hours);
    }

    /**
     * Returns null when the message can't have a monitor of its own.
     */
    private function getMonitorSlug(?Schedule $schedule, MessageContext $context, Envelope $envelope): ?string
    {
        [$message, $slug] = self::resolveMessage($context->name, $envelope);

        if (null === $slug || $this->isExcluded($slug, $message)) {
            return null;
        }

        if (null === $schedule) {
            return $slug;
        }

        $isInSchedule = false;
        $isStatic = false;
        $usages = 0;

        foreach ($schedule->getRecurringMessages() as $recurringMessage) {
            $provider = $recurringMessage->getProvider();
            $isCurrent = $recurringMessage->getId() === $context->id;

            if ($isCurrent && self::hasEndDate($recurringMessage->getTrigger())) {
                $this->logSkippedSchedule($slug, 'Sentry would expect check-ins after the schedule ends.');

                return null;
            }

            if ($isCurrent) {
                $isInSchedule = true;
                $isStatic = $provider instanceof StaticMessageProvider;
            }

            if (!$provider instanceof StaticMessageProvider) {
                continue;
            }

            foreach ($provider->getMessages($context) as $otherMessage) {
                [$otherMessage, $otherSlug] = self::resolveMessage($context->name, $otherMessage);

                if ($otherSlug !== $slug || $this->isExcluded($slug, $otherMessage)) {
                    continue;
                }

                if ($isCurrent || !self::hasEndDate($recurringMessage->getTrigger())) {
                    ++$usages;
                }
            }
        }

        if (!$isInSchedule) {
            return null;
        }

        // Other providers decide their messages when they run, so they're only checked against the static ones
        if ($usages > ($isStatic ? 1 : 0)) {
            $this->warnOnce('shared|' . $slug, \sprintf('Not monitoring the scheduled messages with the slug "%s" because more than one recurring message uses it. Use SentryMonitorStamp to give each message a distinct slug.', $slug));

            return null;
        }

        return $slug;
    }

    /**
     * The schedule contains the wrapper, but the worker may receive only the inner envelope.
     * Resolve both to the same message and slug for exclusions and duplicate detection.
     *
     * @return array{object, string|null}
     */
    private static function resolveMessage(string $scheduleName, object $message): array
    {
        $stamp = null;

        while ($message instanceof Envelope || $message instanceof RedispatchMessage) {
            if ($message instanceof RedispatchMessage) {
                $message = $message->envelope;
                continue;
            }

            $stamp = $message->last(SentryMonitorStamp::class) ?? $stamp;
            $message = $message->getMessage();
        }

        $slug = null !== $stamp ? self::normalizeCustomSlug($stamp->getSlug()) : null;

        return [$message, $slug ?? self::createSlug($scheduleName, $message)];
    }

    private static function normalizeCustomSlug(string $slug): ?string
    {
        // Don't turn command options such as "report --token=secret" into monitor names.
        if (preg_match('/(?:^|\s)--?\w[\w-]*(?:=|\s)/', trim($slug))) {
            return null;
        }

        $slug = (string) preg_replace('/[^a-z0-9_]+/', '-', strtolower($slug));
        // Keep the first separator in a run, so "daily__--report" becomes "daily_report".
        $slug = (string) preg_replace('/([-_])[-_]+/', '$1', $slug);
        $slug = rtrim(substr(ltrim($slug, '-_'), 0, self::MAX_SLUG_LENGTH), '-_');

        return '' === $slug || ctype_digit($slug) ? null : $slug;
    }

    private static function createSlug(string $scheduleName, object $message): ?string
    {
        $name = self::getMessageName($message);

        if (null === $name) {
            return null;
        }

        $slug = trim((string) preg_replace('/[^a-z0-9_]+/', '-', strtolower($scheduleName . '-' . $name)), '-');

        if (\strlen($slug) <= self::MAX_SLUG_LENGTH) {
            return $slug;
        }

        // The hash keeps slugs that share a long prefix apart
        $hash = hash('crc32b', $slug);

        return rtrim(substr($slug, 0, self::MAX_SLUG_LENGTH - \strlen($hash) - 1), '-') . '-' . $hash;
    }

    private static function getMessageName(object $message): ?string
    {
        if ($message instanceof RunCommandMessage) {
            // Arguments and options can contain secrets. Only accept a command name
            // in the first position, so a leading option's value can't become the slug.
            // For `"app:send-report" 42 --api-key=secret`, group 2 captures `app:send-report`.
            return preg_match('/^\s*(["\']?)(\w[\w:.-]*)\1(?:\s|$)/', (string) $message, $matches) ? $matches[2] : null;
        }

        if ($message instanceof ServiceCallMessage) {
            return (string) $message;
        }

        $class = new \ReflectionClass($message);

        // Anonymous class names contain the file path
        if ($class->isAnonymous()) {
            return null;
        }

        // SendDailyReportMessage becomes Send-Daily-Report-Message, and HTMLReport becomes HTML-Report
        return (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '-', $class->getShortName());
    }

    /**
     * Returns true when another worker will start the check-in.
     */
    private function prepareRedispatch(Envelope $envelope, ?MonitorConfigStamp $configStamp): bool
    {
        $message = $envelope->getMessage();

        // Before Symfony 8.2 the handler forwards the inner envelope, including on retries.
        if ($message instanceof RedispatchMessage) {
            $inner = Envelope::wrap($message->envelope, [new TransportNamesStamp($message->transportNames)]);
            $stamp = $inner->last(ScheduledStamp::class);
            if (null !== $configStamp && null !== $stamp) {
                $this->redispatches[$stamp] = $configStamp;
            }

            return $this->hasSenders($inner);
        }

        return \array_key_exists(self::REDISPATCH_STAMP, $envelope->all()) && $this->hasSenders($envelope);
    }

    /**
     * Whether a transport other than the sync one, which handles the message in the same run, takes the message.
     */
    private function hasSenders(Envelope $envelope): bool
    {
        if (null === $this->sendersLocator) {
            return true;
        }

        try {
            foreach ($this->sendersLocator->getSenders($envelope) as $sender) {
                if (!$sender instanceof SyncTransport) {
                    return true;
                }
            }
        } catch (\Throwable $exception) {
            // Such as a transport name that doesn't exist, which fails the run anyway
            $messageName = self::getMessageName($envelope->getMessage()) ?? \get_class($envelope->getMessage());
            $this->warnOnce('transport|' . $messageName, 'Failed to send a cron check-in for a scheduled message.', ['exception' => $exception]);

            return true;
        }

        return false;
    }

    private function isExcluded(string $slug, object $message): bool
    {
        if ([] === $this->excludedMessages) {
            return false;
        }

        $names = [$slug];

        // Their class would match every command or service call
        if ($message instanceof RunCommandMessage) {
            $names[] = (string) $message;
            $commandName = self::getMessageName($message);

            if (null !== $commandName) {
                $names[] = $commandName;
            }
        } elseif ($message instanceof ServiceCallMessage) {
            $names[] = (string) $message;
        } else {
            $names[] = \get_class($message);
        }

        foreach ($this->excludedMessages as $excluded) {
            if (!preg_match('/^\/.+\/[a-zA-Z]*$/', $excluded)) {
                if (\in_array(ltrim($excluded, '\\'), $names, true)) {
                    return true;
                }

                continue;
            }

            foreach ($names as $name) {
                // Without the @, PHP raises a warning for an invalid pattern
                $result = @preg_match($excluded, $name);

                if (false === $result) {
                    $this->warnOnce('pattern|' . $excluded, \sprintf('Ignoring the invalid regular expression "%s" in the excluded messages of the scheduler.', $excluded));

                    continue 2;
                }

                if (1 === $result) {
                    return true;
                }
            }
        }

        return false;
    }

    private function logException(\Throwable $exception): void
    {
        $this->getLogger()->warning('Failed to send a cron check-in for a scheduled message.', ['exception' => $exception]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function warnOnce(string $key, string $message, array $context = []): void
    {
        if ($this->shouldLog($key)) {
            $this->getLogger()->warning($message, $context);
        }
    }

    private function logSkippedSchedule(string $slug, string $reason): void
    {
        if ($this->shouldLog($reason . '|' . $slug)) {
            $this->getLogger()->debug(\sprintf('Not monitoring the scheduled messages with the slug "%s" because %s', $slug, $reason));
        }
    }

    private function shouldLog(string $key): bool
    {
        // A binary MD5 digest takes 16 bytes. Keep shorter keys as they are.
        if (\strlen($key) >= 16) {
            $key = md5($key, true);
        }

        if (isset($this->loggedMessages[$key])) {
            return false;
        }

        $this->loggedMessages[$key] = true;

        return true;
    }

    private function getLogger(): LoggerInterface
    {
        $client = $this->hub->getClient();

        return null !== $client ? $client->getOptions()->getLoggerOrNullLogger() : new NullLogger();
    }
}
