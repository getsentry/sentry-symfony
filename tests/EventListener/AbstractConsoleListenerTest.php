<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\EventListener;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\SentryBundle\EventListener\ConsoleListener;
use Sentry\SentryBundle\Sentry;
use Sentry\State\GlobalScope;
use Sentry\State\IsolationScope;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;

abstract class AbstractConsoleListenerTest extends TestCase
{
    /**
     * @var MockObject&Sentry
     */
    private $sentry;

    protected function setUp(): void
    {
        $this->sentry = $this->createMock(Sentry::class);
    }

    /**
     * @dataProvider handleConsoleCommmandEventDataProvider
     *
     * @param array<string, string> $expectedTags
     * @param array<string, string> $expectedExtra
     */
    public function testHandleConsoleCommandEvent(ConsoleCommandEvent $consoleEvent, array $expectedTags, array $expectedExtra): void
    {
        $listenerClass = static::getListenerClass();
        $scope = new IsolationScope();
        $listener = new $listenerClass($this->sentry);

        $this->sentry->expects($this->once())
            ->method('pushIsolationScope')
            ->willReturn($scope);

        $listener->handleConsoleCommandEvent($consoleEvent);

        $event = (new GlobalScope())->merge($scope)->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame($expectedTags, $event->getTags());
        $this->assertSame($expectedExtra, $event->getExtra());
    }

    /**
     * @return \Generator<mixed>
     */
    public function handleConsoleCommmandEventDataProvider(): \Generator
    {
        yield [
            new ConsoleCommandEvent(null, new ArrayInput([]), new NullOutput()),
            [],
            [],
        ];

        yield [
            new ConsoleCommandEvent(new Command(), new ArrayInput([]), new NullOutput()),
            [],
            [],
        ];

        yield [
            new ConsoleCommandEvent(new Command('foo:bar'), new ArrayInput([]), new NullOutput()),
            ['console.command' => 'foo:bar'],
            [],
        ];

        $command = new Command('foo:bar');
        $command->setDefinition(new InputDefinition([
            new InputArgument('command'),
            new InputOption('foo', null, InputOption::VALUE_REQUIRED),
        ]));

        yield [
            new ConsoleCommandEvent($command, new ArgvInput(['bin/console', 'foo:bar', '--foo=bar']), new NullOutput()),
            ['console.command' => 'foo:bar'],
            ['Full command' => "'foo:bar' --foo=bar"],
        ];
    }

    /**
     * @param string[] $argv
     *
     * @dataProvider handleConsoleCommandEventFiltersSensitiveValuesDataProvider
     */
    public function testHandleConsoleCommandEventFiltersSensitiveValues(array $argv, string $expectedFullCommand): void
    {
        $listenerClass = static::getListenerClass();
        $scope = new IsolationScope();
        $listener = new $listenerClass($this->sentry);

        $this->sentry->expects($this->once())
            ->method('pushIsolationScope')
            ->willReturn($scope);

        $command = new Command('app:import');
        $command->setDefinition(new InputDefinition([
            new InputArgument('command'),
            new InputArgument('token'),
            new InputOption('password', 'p', InputOption::VALUE_REQUIRED),
            new InputOption('limit', null, InputOption::VALUE_REQUIRED),
            new InputOption('force', 'f', InputOption::VALUE_NONE),
        ]));

        $input = new ArgvInput($argv);

        // Like the application, which ignores invalid input until the command runs
        try {
            $input->bind($command->getDefinition());
        } catch (ExceptionInterface $exception) {
        }

        $listener->handleConsoleCommandEvent(new ConsoleCommandEvent($command, $input, new NullOutput()));

        $event = (new GlobalScope())->merge($scope)->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['Full command' => $expectedFullCommand], $event->getExtra());
    }

    /**
     * @return \Generator<mixed>
     */
    public function handleConsoleCommandEventFiltersSensitiveValuesDataProvider(): \Generator
    {
        yield 'The value of a sensitive option given after "="' => [
            ['bin/console', 'app:import', '--password=secret', '--limit=10'],
            "'app:import' --password=[Filtered] --limit=10",
        ];

        yield 'The value of a sensitive option given as separate token' => [
            ['bin/console', 'app:import', '--password', 'secret'],
            "'app:import' --password [Filtered]",
        ];

        yield 'The value of a sensitive option given with its shortcut' => [
            ['bin/console', 'app:import', '-p', 'secret'],
            "'app:import' -p [Filtered]",
        ];

        yield 'The value of a sensitive option given right after its shortcut' => [
            ['bin/console', 'app:import', '-psecret'],
            "'app:import' -p[Filtered]",
        ];

        yield 'The value of a sensitive option that is escaped' => [
            ['bin/console', 'app:import', '--password=my secret'],
            "'app:import' --password=[Filtered]",
        ];

        yield 'The value of a sensitive argument' => [
            ['bin/console', 'app:import', 'abc123', '--limit=10'],
            "'app:import' [Filtered] --limit=10",
        ];

        yield 'The value of a sensitive option given right after combined shortcuts' => [
            ['bin/console', 'app:import', '-fpsecret'],
            "'app:import' -fp[Filtered]",
        ];

        yield 'The arguments and options of an invalid input are filtered' => [
            ['bin/console', 'app:import', '--unknown', '--password=secret'],
            "'app:import' [Filtered]",
        ];
    }

    public function testHandleConsoleTerminateEvent(): void
    {
        $listenerClass = static::getListenerClass();
        $listener = new $listenerClass($this->sentry);

        $this->sentry->expects($this->once())
            ->method('popIsolationScope');

        $listener->handleConsoleTerminateEvent(new ConsoleTerminateEvent(new Command(), new ArrayInput([]), new NullOutput(), 0));
    }

    /**
     * @dataProvider handleConsoleErrorEventDataProvider
     */
    public function testHandleConsoleErrorEvent(bool $captureErrors): void
    {
        $scope = new IsolationScope();
        $consoleEvent = new ConsoleErrorEvent(new ArrayInput([]), new NullOutput(), new \Exception());
        $listenerClass = static::getListenerClass();
        $listener = new $listenerClass($this->sentry, $captureErrors);

        $this->sentry->expects($this->once())
            ->method('configureIsolationScope')
            ->willReturnCallback(static function (callable $callback) use ($scope): void {
                $callback($scope);
            });

        $this->sentry->expects($captureErrors ? $this->once() : $this->never())
            ->method('captureEvent')
            ->with(
                $this->anything(),
                $this->logicalAnd(
                    $this->isInstanceOf(EventHint::class),
                    $this->callback(static function (EventHint $subject) use ($consoleEvent) {
                        self::assertSame($consoleEvent->getError(), $subject->exception);
                        self::assertNotNull($subject->mechanism);
                        self::assertFalse($subject->mechanism->isHandled());

                        return true;
                    })
                )
            );

        $listener->handleConsoleErrorEvent($consoleEvent);

        $event = (new GlobalScope())->merge($scope)->applyToEvent(Event::createEvent());

        $this->assertNotNull($event);
        $this->assertSame(['console.command.exit_code' => '1'], $event->getTags());
    }

    /**
     * @return \Generator<mixed>
     */
    public function handleConsoleErrorEventDataProvider(): \Generator
    {
        yield [true];
        yield [false];
    }

    /**
     * @return class-string<ConsoleListener>
     */
    abstract protected static function getListenerClass(): string;
}
