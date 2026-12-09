<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\Monolog;

use Monolog\Level as MonologLevel;
use Monolog\Logger as MonologLogger;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel as PsrLogLevel;
use Sentry\SentryBundle\Monolog\LogsHandler;

final class LogsHandlerTest extends TestCase
{
    public function testHandleReturnsFalseBelowThresholdEvenWhenBubbleFalse(): void
    {
        $handler = new LogsHandler(MonologLogger::WARNING, false);

        $this->assertFalse($handler->handle($this->createRecord(MonologLogger::DEBUG)));
    }

    public function testHandleReturnsFalseAboveThresholdWhenBubbleTrue(): void
    {
        $handler = new LogsHandler(MonologLogger::DEBUG, true);

        $this->assertFalse($handler->handle($this->createRecord(MonologLogger::WARNING)));
    }

    public function testHandleReturnsTrueAboveThresholdWhenBubbleFalse(): void
    {
        $handler = new LogsHandler(MonologLogger::DEBUG, false);

        $this->assertTrue($handler->handle($this->createRecord(MonologLogger::WARNING)));
    }

    /**
     * @dataProvider levelProvider
     *
     * @param int|string|MonologLevel $level
     *
     * @phpstan-param value-of<MonologLevel::VALUES>|value-of<MonologLevel::NAMES>|MonologLevel|PsrLogLevel::* $level
     */
    public function testHandlerAcceptsVariousTypesAsLevel($level): void
    {
        $handler = new LogsHandler($level, false);

        $this->assertTrue($handler->handle($this->createRecord(MonologLogger::WARNING)));
    }

    /**
     * @return iterable<array{0: int|string|MonologLevel}>
     */
    public static function levelProvider(): iterable
    {
        yield [MonologLogger::DEBUG];
        yield ['DEBUG'];
        yield [PsrLogLevel::DEBUG];

        if (class_exists(MonologLevel::class)) {
            yield [MonologLevel::Debug];
        }
    }

    public function testHandlerFallbacksToInfoOnInvalidLevel(): void
    {
        /** @phpstan-ignore-next-line */
        $handler = new LogsHandler(123124213, false);

        $this->assertFalse($handler->handle($this->createRecord(MonologLogger::DEBUG)));
        $this->assertTrue($handler->handle($this->createRecord(MonologLogger::WARNING)));
    }

    /**
     * Monolog >= 3 passes a {@see LogRecord} to the handlers, older versions pass an array.
     *
     * @phpstan-param value-of<MonologLevel::VALUES> $level
     *
     * @return array<string, mixed>|LogRecord
     */
    private function createRecord(int $level)
    {
        $datetime = new \DateTimeImmutable();

        if (class_exists(LogRecord::class)) {
            return new LogRecord($datetime, 'test', MonologLevel::from($level), 'msg');
        }

        return [
            'message' => 'msg',
            'context' => [],
            'level' => $level,
            'level_name' => MonologLogger::getLevelName($level),
            'channel' => 'test',
            'datetime' => $datetime,
            'extra' => [],
        ];
    }
}
