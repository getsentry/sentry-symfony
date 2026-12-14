<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Scheduler;

use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;
use Sentry\MonitorScheduleUnit;
use Symfony\Component\Messenger\Stamp\StampInterface;

if (!interface_exists(StampInterface::class)) {
    return;
}

/**
 * Carries the schedule across transports so workers needn't rebuild it and register callbacks.
 * Deploy this class to consumers before enabling scheduler monitoring on producers.
 *
 * @internal
 */
final class MonitorConfigStamp implements StampInterface
{
    /**
     * @var array<string, int|string|null>
     */
    private $config;

    /**
     * @param array<string, int|string|null> $config
     */
    public function __construct(array $config)
    {
        $this->config = $config;
    }

    /**
     * @return array<string, int|string|null>
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    public function toMonitorConfig(string $id, string $slug): ?MonitorConfig
    {
        if (($this->config['id'] ?? null) !== $id || ($this->config['slug'] ?? null) !== $slug) {
            return null;
        }

        $type = $this->config['type'] ?? null;
        $value = $this->config['value'] ?? null;

        if (MonitorSchedule::TYPE_CRONTAB === $type) {
            return self::createCrontabMonitorConfig($value, $this->config['timezone'] ?? null);
        }

        if (MonitorSchedule::TYPE_INTERVAL === $type) {
            return self::createIntervalMonitorConfig($value, $this->config['unit'] ?? null);
        }

        return null;
    }

    /**
     * @param int|string|null $value
     * @param int|string|null $timezone
     */
    private static function createCrontabMonitorConfig($value, $timezone): ?MonitorConfig
    {
        if (!\is_string($value) || '' === $value) {
            return null;
        }

        if (null !== $timezone && !\is_string($timezone)) {
            return null;
        }

        // Symfony's XML encoder decodes an empty <timezone/> element as an empty string.
        if ('' === $timezone) {
            $timezone = null;
        }

        return new MonitorConfig(MonitorSchedule::crontab($value), null, null, $timezone);
    }

    /**
     * @param int|string|null $value
     * @param int|string|null $unit
     */
    private static function createIntervalMonitorConfig($value, $unit): ?MonitorConfig
    {
        // Symfony's XML encoder returns interval values as strings.
        if (\is_string($value) && (string) (int) $value === $value) {
            $value = (int) $value;
        }

        if (!\is_int($value) || $value < 1) {
            return null;
        }

        $units = [
            'minute' => MonitorScheduleUnit::minute(),
            'hour' => MonitorScheduleUnit::hour(),
            'day' => MonitorScheduleUnit::day(),
            'week' => MonitorScheduleUnit::week(),
        ];

        if (!\is_string($unit) || !isset($units[$unit])) {
            return null;
        }

        return new MonitorConfig(MonitorSchedule::interval($value, $units[$unit]));
    }
}
