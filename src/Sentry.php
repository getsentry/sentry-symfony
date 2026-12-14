<?php

declare(strict_types=1);

namespace Sentry\SentryBundle;

use Sentry\Attachment\Attachment;
use Sentry\Breadcrumb;
use Sentry\CheckInStatus;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\EventId;
use Sentry\Integration\IntegrationInterface;
use Sentry\Logs\Logs;
use Sentry\Metrics\Metrics;
use Sentry\MonitorConfig;
use Sentry\NoOpClient;
use Sentry\Profiling\Profiles;
use Sentry\SentrySdk;
use Sentry\Severity;
use Sentry\State\GlobalScope;
use Sentry\State\IsolationScope;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;

use function Sentry\addAttachment;
use function Sentry\addBreadcrumb;
use function Sentry\addFeatureFlag;
use function Sentry\captureCheckIn;
use function Sentry\captureEvent;
use function Sentry\captureException;
use function Sentry\captureLastError;
use function Sentry\captureMessage;
use function Sentry\configureIsolationScope;
use function Sentry\continueTrace;
use function Sentry\getBaggage;
use function Sentry\getOtlpTracesEndpointUrl;
use function Sentry\getTraceparent;
use function Sentry\logger;
use function Sentry\metrics;
use function Sentry\profiler;
use function Sentry\startTransaction;
use function Sentry\trace;
use function Sentry\withIsolationScope;
use function Sentry\withMonitor;

/**
 * Dependency-injection entry point to the Sentry PHP SDK.
 *
 * Replaces {@see \Sentry\State\HubInterface} from version 5.x of the bundle.
 * Every method forwards to the SDK state in {@see SentrySdk} and the `\Sentry\*`
 * functions, so injected services and global SDK functions all work on the same
 * scopes.
 */
class Sentry
{
    /**
     * Returns the client bound to the given (or current) isolation scope, or
     * the global scope client if none is bound to the isolation scope.
     */
    public function getClient(?IsolationScope $isolationScope = null): ClientInterface
    {
        return SentrySdk::getClient($isolationScope);
    }

    /**
     * Binds a client to the global scope. Passing null binds a {@see NoOpClient}.
     */
    public function bindClient(?ClientInterface $client = null): void
    {
        SentrySdk::getGlobalScope()->setClient($client ?? new NoOpClient());
    }

    /**
     * Returns the process-global scope.
     */
    public function getGlobalScope(): GlobalScope
    {
        return SentrySdk::getGlobalScope();
    }

    /**
     * Returns the isolation scope for the current runtime context.
     */
    public function getIsolationScope(): IsolationScope
    {
        return SentrySdk::getIsolationScope();
    }

    /**
     * Returns the ID of the last event captured in the current runtime context.
     */
    public function getLastEventId(): ?EventId
    {
        return SentrySdk::getLastEventId();
    }

    /**
     * Returns the integration instance if it is installed on the active client.
     *
     * @param string $className The FQCN of the integration
     *
     * @phpstan-template T of IntegrationInterface
     *
     * @phpstan-param class-string<T> $className
     *
     * @phpstan-return T|null
     */
    public function getIntegration(string $className): ?IntegrationInterface
    {
        return SentrySdk::getClient()->getIntegration($className);
    }

    /**
     * Forks the current isolation scope until {@see popIsolationScope()} is called.
     */
    public function pushIsolationScope(): IsolationScope
    {
        return SentrySdk::pushIsolationScope();
    }

    /**
     * Restores the isolation scope that was active before the last {@see pushIsolationScope()} call.
     *
     * @return bool Whether there was a pushed isolation scope to pop
     */
    public function popIsolationScope(): bool
    {
        return SentrySdk::popIsolationScope();
    }

    /**
     * Runs the callback with a fork of the current isolation scope, or with the
     * given isolation scope as-is.
     *
     * @phpstan-template T
     *
     * @phpstan-param callable(IsolationScope): T $callback
     *
     * @return mixed The callback's return value
     *
     * @phpstan-return T
     */
    public function withIsolationScope(callable $callback, ?IsolationScope $isolationScope = null)
    {
        return withIsolationScope($callback, $isolationScope);
    }

    /**
     * Calls the given callback passing to it the current isolation scope.
     *
     * @param callable(IsolationScope): void $callback
     */
    public function configureIsolationScope(callable $callback): void
    {
        configureIsolationScope($callback);
    }

    /**
     * Starts an isolated runtime context for the current logical execution.
     */
    public function startContext(?IsolationScope $isolationScope = null): void
    {
        SentrySdk::startContext($isolationScope);
    }

    /**
     * Ends and flushes the active runtime context for the current logical execution.
     *
     * @param int|null $timeout The maximum number of seconds to wait while flushing the client transport
     */
    public function endContext(?int $timeout = null): void
    {
        SentrySdk::endContext($timeout);
    }

    /**
     * Executes the given callback within an isolated runtime context.
     *
     * @param int|null $timeout The maximum number of seconds to wait while flushing the client transport
     *
     * @phpstan-template T
     *
     * @phpstan-param callable(): T $callback
     *
     * @return mixed The callback's return value
     *
     * @phpstan-return T
     */
    public function withContext(callable $callback, ?int $timeout = null)
    {
        return SentrySdk::withContext($callback, $timeout);
    }

    /**
     * Captures a message event and sends it to Sentry.
     */
    public function captureMessage(string $message, ?Severity $level = null, ?EventHint $hint = null): ?EventId
    {
        return captureMessage($message, $level, $hint);
    }

    /**
     * Captures an exception event and sends it to Sentry.
     */
    public function captureException(\Throwable $exception, ?EventHint $hint = null): ?EventId
    {
        return captureException($exception, $hint);
    }

    /**
     * Captures a new event using the provided data.
     */
    public function captureEvent(Event $event, ?EventHint $hint = null): ?EventId
    {
        return captureEvent($event, $hint);
    }

    /**
     * Logs the most recent error (obtained with {@see error_get_last()}).
     */
    public function captureLastError(?EventHint $hint = null): ?EventId
    {
        return captureLastError($hint);
    }

    /**
     * Captures a check-in and sends it to Sentry.
     *
     * @param int|float|null $duration The duration of the check-in
     */
    public function captureCheckIn(string $slug, CheckInStatus $status, $duration = null, ?MonitorConfig $monitorConfig = null, ?string $checkInId = null): ?string
    {
        return captureCheckIn($slug, $status, $duration, $monitorConfig, $checkInId);
    }

    /**
     * Executes the given callable while wrapping it in a monitor check-in.
     *
     * @phpstan-template T
     *
     * @phpstan-param callable(): T $callback
     *
     * @return mixed The callback's return value
     *
     * @phpstan-return T
     */
    public function withMonitor(string $slug, callable $callback, ?MonitorConfig $monitorConfig = null)
    {
        return withMonitor($slug, $callback, $monitorConfig);
    }

    /**
     * Records a new breadcrumb on the current isolation scope.
     *
     * @param Breadcrumb|string    $category  The category of the breadcrumb, or a Breadcrumb instance
     * @param string|null          $message   Breadcrumb message
     * @param array<string, mixed> $metadata  Additional information about the breadcrumb
     * @param string               $level     The error level of the breadcrumb
     * @param string               $type      The type of the breadcrumb
     * @param float|null           $timestamp Optional timestamp of the breadcrumb
     */
    public function addBreadcrumb($category, ?string $message = null, array $metadata = [], string $level = Breadcrumb::LEVEL_INFO, string $type = Breadcrumb::TYPE_DEFAULT, ?float $timestamp = null): void
    {
        addBreadcrumb($category, $message, $metadata, $level, $type, $timestamp);
    }

    /**
     * Adds a feature flag evaluation to the current isolation scope.
     * Non-boolean values are ignored.
     *
     * @param mixed $result
     */
    public function addFeatureFlag(string $name, $result): void
    {
        if (!\is_bool($result)) {
            return;
        }

        addFeatureFlag($name, $result);
    }

    /**
     * Adds an attachment to the current isolation scope.
     */
    public function addAttachment(Attachment $attachment): void
    {
        addAttachment($attachment);
    }

    /**
     * Starts a new transaction and returns it.
     *
     * @param array<string, mixed> $customSamplingContext
     */
    public function startTransaction(TransactionContext $context, array $customSamplingContext = []): Transaction
    {
        return startTransaction($context, $customSamplingContext);
    }

    /**
     * Executes the given callable while wrapping it in a child span of the active span.
     *
     * @phpstan-template T
     *
     * @phpstan-param callable(IsolationScope): T $trace
     *
     * @return mixed The callback's return value
     *
     * @phpstan-return T
     */
    public function trace(callable $trace, SpanContext $context)
    {
        return trace($trace, $context);
    }

    /**
     * Continues a trace based on incoming trace and baggage header values.
     */
    public function continueTrace(string $sentryTrace, string $baggage): TransactionContext
    {
        return continueTrace($sentryTrace, $baggage);
    }

    /**
     * Returns the current Sentry traceparent header value.
     */
    public function getTraceparent(?IsolationScope $scope = null): string
    {
        return getTraceparent($scope);
    }

    /**
     * Returns the current Sentry baggage header value.
     */
    public function getBaggage(?IsolationScope $scope = null): string
    {
        return getBaggage($scope);
    }

    /**
     * Returns the active transaction on the current isolation scope, if any.
     */
    public function getTransaction(): ?Transaction
    {
        return SentrySdk::getIsolationScope()->getTransaction();
    }

    /**
     * Returns the active span on the current isolation scope, if any.
     */
    public function getSpan(): ?Span
    {
        return SentrySdk::getIsolationScope()->getSpan();
    }

    /**
     * Sets the active span on the current isolation scope.
     *
     * @return $this
     */
    public function setSpan(?Span $span): self
    {
        SentrySdk::getIsolationScope()->setSpan($span);

        return $this;
    }

    /**
     * Returns the OTLP traces endpoint configured for the current client.
     */
    public function getOtlpTracesEndpointUrl(): ?string
    {
        return getOtlpTracesEndpointUrl();
    }

    /**
     * Returns the Sentry Logs client.
     */
    public function logger(): Logs
    {
        return logger();
    }

    /**
     * Returns the Sentry Metrics client.
     */
    public function metrics(): Metrics
    {
        return metrics();
    }

    /**
     * Returns the Sentry Profiles client.
     */
    public function profiler(): Profiles
    {
        return profiler();
    }

    /**
     * Flushes all buffered telemetry data.
     *
     * @param int|null $timeout The maximum number of seconds to wait while flushing the client transport
     */
    public function flush(?int $timeout = null): void
    {
        if (null === $timeout) {
            SentrySdk::flush();

            return;
        }

        \call_user_func([SentrySdk::class, 'flush'], $timeout);
    }
}
