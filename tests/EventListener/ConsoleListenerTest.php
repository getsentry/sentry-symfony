<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\EventListener;

use Sentry\Event;
use Sentry\SentryBundle\EventListener\ConsoleListener;
use Sentry\SentryBundle\Sentry;
use Sentry\State\GlobalScope;
use Sentry\State\IsolationScope;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\NullOutput;

final class ConsoleListenerTest extends AbstractConsoleListenerTest
{
    /**
     * {@inheritdoc}
     */
    protected static function getListenerClass(): string
    {
        return ConsoleListener::class;
    }

    public function testCommandContextRestoresTheFilteredOuterCommandAfterANestedCommand(): void
    {
        $listener = new ConsoleListener($this->createMock(Sentry::class));
        $command = new Command('worker');
        $command->addArgument('command', InputArgument::REQUIRED);
        $command->addOption('password', null, InputOption::VALUE_REQUIRED);
        $input = new ArgvInput(['bin/console', 'worker', '--password=secret']);
        $input->bind($command->getDefinition());
        $output = new NullOutput();
        $listener->handleConsoleCommandEvent(new ConsoleCommandEvent($command, $input, $output));

        $nested = new Command('nested');
        $nestedInput = new ArgvInput(['bin/console']);
        $listener->handleConsoleCommandEvent(new ConsoleCommandEvent($nested, $nestedInput, $output));
        $listener->handleConsoleTerminateEvent(new ConsoleTerminateEvent($nested, $nestedInput, $output, 0));

        $scope = new IsolationScope();
        $listener->applyCommandContext($scope);
        $event = (new GlobalScope())->merge($scope)->applyToEvent(Event::createEvent());
        $this->assertNotNull($event);
        $this->assertSame(['console.command' => 'worker'], $event->getTags());
        $this->assertSame(['Full command' => 'worker --password=[Filtered]'], $event->getExtra());

        $listener->handleConsoleTerminateEvent(new ConsoleTerminateEvent($command, $input, $output, 0));
        $scope = new IsolationScope();
        $listener->applyCommandContext($scope);
        $event = (new GlobalScope())->merge($scope)->applyToEvent(Event::createEvent());
        $this->assertNotNull($event);
        $this->assertSame([], $event->getTags());
        $this->assertSame([], $event->getExtra());
    }
}
