<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\EventListener;

use Sentry\DataCollection\DataCollectionPolicy;
use Sentry\DataCollection\KeyValueCollectionBehavior;
use Sentry\DataCollection\KeyValueDataFilter;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\ExceptionMechanism;
use Sentry\Logs\Logs;
use Sentry\Metrics\TraceMetrics;
use Sentry\State\HubInterface;
use Sentry\State\Scope;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputOption;

/**
 * This listener handles all errors thrown while running a console command and
 * logs them to Sentry.
 *
 * @final since version 4.1
 */
class ConsoleListener
{
    /**
     * @var HubInterface The current hub
     */
    private $hub;

    /**
     * @var bool Whether to capture console errors
     */
    private $captureErrors;

    /**
     * Constructor.
     *
     * @param HubInterface $hub           The current hub
     * @param bool         $captureErrors Whether to capture console errors
     */
    public function __construct(HubInterface $hub, bool $captureErrors = true)
    {
        $this->hub = $hub;
        $this->captureErrors = $captureErrors;
    }

    /**
     * Handles the execution of a console command by pushing a new {@see Scope}.
     *
     * @param ConsoleCommandEvent $event The event
     */
    public function handleConsoleCommandEvent(ConsoleCommandEvent $event): void
    {
        $scope = $this->hub->pushScope();
        $command = $event->getCommand();
        $input = $event->getInput();

        if (null !== $command && null !== $command->getName()) {
            $scope->setTag('console.command', $command->getName());
        }

        if ($input instanceof ArgvInput) {
            $scope->setExtra('Full command', $this->getFullCommand($input, $command));
        }
    }

    /**
     * Gets the command as it was run. The data collection options filter the values
     * of arguments and options with a sensitive name, e.g. "app:import --password=secret"
     * becomes "app:import --password=[Filtered]".
     */
    private function getFullCommand(ArgvInput $input, ?Command $command): string
    {
        if (DataCollectionPolicy::fromHub($this->hub)->isLegacyMode()) {
            return (string) $input;
        }

        if (null === $command) {
            return KeyValueDataFilter::FILTERED_VALUE;
        }

        $definition = $command->getDefinition();

        try {
            // A copy is bound to not change the input of the command
            $boundInput = clone $input;
            $boundInput->bind($definition);
        } catch (ExceptionInterface $exception) {
            // The tokens after an invalid one, e.g. an unknown option, are not parsed,
            // so it is unknown whether their values are sensitive so we assume they are.
            $commandName = $command->getName();

            return null !== $commandName && '' !== $commandName
                ? $input->escapeToken($commandName) . ' ' . KeyValueDataFilter::FILTERED_VALUE
                : KeyValueDataFilter::FILTERED_VALUE;
        }

        $filter = new KeyValueDataFilter(KeyValueCollectionBehavior::denyList());
        $parts = [];

        $arguments = $boundInput->getArguments();
        $filteredArguments = $filter->filterKeyValueData($arguments) ?? $arguments;

        if (!$definition->hasArgument('command') && null !== $command->getName() && '' !== $command->getName()) {
            $parts[] = $input->escapeToken($command->getName());
        }

        foreach ($definition->getArguments() as $name => $argument) {
            if (!\array_key_exists($name, $arguments)) {
                continue;
            }

            $rawValue = $arguments[$name];
            if (null === $rawValue || [] === $rawValue || (!$argument->isRequired() && $rawValue === $argument->getDefault())) {
                continue;
            }

            $isFiltered = KeyValueDataFilter::FILTERED_VALUE === ($filteredArguments[$name] ?? null);

            foreach (\is_array($rawValue) ? $rawValue : [$rawValue] as $value) {
                if ($isFiltered) {
                    $parts[] = KeyValueDataFilter::FILTERED_VALUE;
                } elseif (\is_scalar($value)) {
                    $parts[] = $input->escapeToken((string) $value);
                }
            }
        }

        $options = $boundInput->getOptions();
        $filteredOptions = $filter->filterKeyValueData($options) ?? $options;

        foreach ($definition->getOptions() as $name => $option) {
            if (!\array_key_exists($name, $options)) {
                continue;
            }

            $rawValue = $options[$name];
            if ($rawValue === $option->getDefault() && !self::hasOption($input, $option)) {
                continue;
            }

            if (!$option->acceptValue()) {
                if (false === $rawValue && method_exists($option, 'isNegatable') && $option->isNegatable()) {
                    $parts[] = '--no-' . $name;
                } elseif (true === $rawValue) {
                    $parts[] = '--' . $name;
                }

                continue;
            }

            $isFiltered = KeyValueDataFilter::FILTERED_VALUE === ($filteredOptions[$name] ?? null);

            foreach (\is_array($rawValue) ? $rawValue : [$rawValue] as $value) {
                if (null === $value) {
                    $parts[] = '--' . $name;
                } elseif ($isFiltered) {
                    $parts[] = '--' . $name . '=' . KeyValueDataFilter::FILTERED_VALUE;
                } elseif (\is_scalar($value)) {
                    $parts[] = '--' . $name . '=' . $input->escapeToken((string) $value);
                }
            }
        }

        return implode(' ', $parts);
    }

    private static function hasOption(ArgvInput $input, InputOption $option): bool
    {
        $names = ['--' . $option->getName()];

        if (method_exists($option, 'isNegatable') && $option->isNegatable()) {
            $names[] = '--no-' . $option->getName();
        }

        $shortcut = $option->getShortcut();
        if (null !== $shortcut) {
            foreach (explode('|', $shortcut) as $short) {
                $names[] = '-' . $short;
            }
        }

        return $input->hasParameterOption($names, true);
    }

    /**
     * Handles the termination of a console command by popping the {@see Scope}.
     *
     * @param ConsoleTerminateEvent $event The event
     */
    public function handleConsoleTerminateEvent(ConsoleTerminateEvent $event): void
    {
        Logs::getInstance()->flush();
        TraceMetrics::getInstance()->flush();
        $this->hub->popScope();
    }

    /**
     * Handles an error that happened while running a console command.
     *
     * @param ConsoleErrorEvent $event The event
     */
    public function handleConsoleErrorEvent(ConsoleErrorEvent $event): void
    {
        $this->hub->configureScope(function (Scope $scope) use ($event): void {
            $scope->setTag('console.command.exit_code', (string) $event->getExitCode());

            if ($this->captureErrors) {
                $hint = EventHint::fromArray([
                    'exception' => $event->getError(),
                    'mechanism' => new ExceptionMechanism(ExceptionMechanism::TYPE_GENERIC, false),
                ]);

                $this->hub->captureEvent(Event::createEvent(), $hint);
            }
        });
    }
}
