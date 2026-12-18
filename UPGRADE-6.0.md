# Upgrade 5.x to 6.0

This version adds support for the underlying [Sentry PHP SDK v5.0](https://github.com/getsentry/sentry-php).
Please refer to the PHP SDK [sentry-php/UPGRADE-5.0.md](https://github.com/getsentry/sentry-php/blob/master/UPGRADE-5.0.md) guide for a complete list of breaking changes.

<details>
<summary>Upgrading with an AI coding agent? Use this prompt.</summary>

```text
Upgrade this project from version 5 to version 6 of the Sentry Symfony SDK (sentry/sentry-symfony).

1. Run `composer require "sentry/sentry-symfony:^6.0" -W`. If composer.json also requires
   sentry/sentry directly, include `"sentry/sentry:^5.0"` in the same command. If the cache:clear
   script that Composer runs at the end fails, the packages are installed anyway — delete any stale
   var/cache directories of non-debug environments (for example `rm -rf var/cache/prod`) because a
   container compiled with 5.x still references the removed Sentry\State\HubAdapter class, and the
   next steps fix the remaining causes.
2. Read vendor/sentry/sentry-symfony/UPGRADE-6.0.md completely. It is the source of truth for every
   breaking change. If the project also uses the PHP SDK directly (the Sentry\ namespace or the
   \Sentry\...() helper functions), read vendor/sentry/sentry/UPGRADE-5.0.md as well. Version 6 is
   newer than what you know about these SDKs, so do not rely on your memory of their API. When the
   guides do not cover something, read the code in vendor/sentry/sentry-symfony/src and
   vendor/sentry/sentry/src instead of guessing.
3. Search the whole project for usages of the SDK: the sentry configuration in config/packages
   (YAML, PHP, or XML, including when@<env> blocks and per-environment config files), the SENTRY_*
   variables in .env files, Monolog handlers in config/packages and service definitions, Twig
   templates (for sentry_w3c_trace_meta), service definitions referencing Sentry classes or aliases
   (such as ConsoleCommandListener or HubInterface), type-hints on Sentry\State\HubInterface,
   everything from the Sentry\ namespace and \Sentry\...() helper functions, and classes that extend
   or decorate SDK types.
4. Apply the changes from the guides to every usage you found.
5. Delete any pre-warmed cache directories of non-debug environments (such as var/cache/prod) if a
   stale compiled container prevents bin/console from booting, then build the container of every
   environment the project deploys, for example with `php bin/console lint:container --env=prod`,
   and lint Twig templates if the project uses Twig (for example
   `php bin/console lint:twig templates --env=prod`). Then run the static analysis and the tests of
   the project, if it has them, and fix what the upgrade broke.

Some changes do not cause an error where you would look for it. Check each of these explicitly:

- Removed options (such as sentry.logger, sentry.messenger.isolate_breadcrumbs_by_message, and
  removed options under sentry.options) and changed option values (such as max_request_body_size
  'none' -> 'never', or spotlight_url with a path no longer having /stream appended when moved to
  spotlight, and setting a URL on spotlight implicitly enabling Spotlight unlike spotlight_url
  alone) either fail only in the environments that load them or behave differently without raising
  an error. The sentry configuration usually sits under when@prod, so the dev and test environments
  keep working while production breaks. Compare every option with the guide.
- The send_default_pii option is gone, and the defaults of the data_collection option collect more
  data than before, whichever value send_default_pii had. What gets collected is a privacy decision
  that is mine to make: apply the restrictive configuration from the guide, which is the closest to
  the old behavior, and list what I could enable on top of it. This only applies if data_collection
  is missing from the configuration or set to null. If the project already configures
  data_collection, send_default_pii was already ignored and the existing data_collection
  configuration keeps applying, so only remove send_default_pii.
- Monolog handlers of the type sentry, services of the class Sentry\Monolog\Handler, and
  Sentry\SentryBundle\Monolog\LogsHandler no longer work, and neither does a hub_id or a
  HubInterface argument. Replace them with handlers from the guide registered as type: service. Note
  that Sentry\Monolog\LogsHandler and Sentry\Monolog\LogToSentryIssueHandler skip records containing
  a Throwable in context['exception']; pair them with Sentry\Monolog\ExceptionToSentryIssueHandler
  when replacing Sentry\Monolog\Handler so logged exceptions are not silently dropped. If you wrap
  them in Monolog buffer handlers, wrap each handler directly in its own buffer handler (not via a
  group handler) so BufferFlushPass detects and flushes them before request or command termination.
- The enable_logs and enable_metrics options are gone, so LogsHandler and \Sentry\metrics() send
  data whenever they are used. Tell me if the project relied on enable_logs or enable_metrics to
  turn them off in some environments.
- Sentry\Metrics\Metrics and \Sentry\metrics() still exist, but they are a different API now
  (replacing \Sentry\traceMetrics()). Code that calls them still has to be migrated.
- The client is never null anymore (getClient() returns a Sentry\NoOpClient when no client is bound,
  or a client with a null DSN when sentry.dsn is unset). Remove dead null checks, replace checks
  that detected an unconfigured SDK with `$client instanceof Sentry\NoOpClient` and/or
  `null === $client->getOptions()->getDsn()`, and tell me where you found them.
- Scope data set before a request is handled, for example in Kernel::boot() or in the boot() method
  of a bundle, is no longer part of the events of that request. The same goes for Messenger messages
  now that sentry.messenger.isolate_context_by_message defaults to true. Move data that should apply
  to every request or message to the global scope, and tell me where you did.
- Do not pass SentrySdk::getIsolationScope() or $sentry->getIsolationScope() into long-lived
  services, factories, or middleware (such as GuzzleTracingMiddleware::trace()), as that pins a
  single scope across requests; omit the argument so the active isolation scope is resolved per
  request.
- Event processors no longer run for check-ins, logs, and metrics. If one filters or scrubs that
  data, move the logic to before_send_check_in, before_send_log, or before_send_metric.
- In before_send_log callbacks, the active span moved from the sentry.trace.parent_span_id
  attribute to Log::getSpanId() (reading the old attribute silently returns null). In
  before_send_metric callbacks, Metric::getSpanId() now returns ?SpanId and must handle null.
- UserDataBag::setSegment()/getSegment() were removed, and a 'segment' key passed to setUser() or
  UserDataBag::createFromArray() no longer errors — it silently moves into user metadata. Replace
  it with a tag or context if the project relied on user segments.
- If the project instantiates Sentry\SentryBundle\EventListener\MessengerListener manually, check
  its constructor arguments carefully: $isolateBreadcrumbsByMessage was removed, so passing two
  booleans no longer fails but silently toggles isolate_context_by_message instead.
- Traced cache pools now implement NamespacedPoolInterface only when the underlying pool supports
  namespaces. Check usages of withSubNamespace() on traced cache pools.

When you are done, give me a summary of what you changed and a separate list of what I have to
decide or check myself — including any deployment pipelines or containers that preserve var/cache
across releases (which must be cleared so a stale 5.x container does not fail looking for
HubAdapter). Include the changes that affect what shows up in Sentry: transactions with HTTP
status codes 301, 305-399, or 401-404 are no longer sent by default, max_value_length now defaults
to null (no truncation), Messenger workers isolate runtime context per message by default,
DedupeIntegration is enabled by default, error events can get a different transaction name, logs
carry a span_id instead of the sentry.trace.parent_span_id attribute, and Monolog logs with PSR-3
placeholders are sent with the interpolated message.
```

</details>

- Composer 2 is required. The bundle reads the version of your application through the Composer runtime API, and `jean85/pretty-package-versions` is no longer a dependency of the bundle. If your code relies on that package, require it in your own `composer.json`.

- The PHP SDK no longer has hubs, so the `Sentry\State\HubInterface` service was removed. Inject `Sentry\SentryBundle\Sentry` instead (or call the `\Sentry\*` functions directly) — both work on the scopes of the current request, command or message:

  ```php
  // Before
  public function __construct(private HubInterface $hub)
  {
  }

  public function __invoke(): void
  {
      $this->hub->configureScope(static function (Scope $scope): void {
          $scope->setTag('feature', 'checkout');
      });

      $this->hub->captureException($exception);
  }

  // After
  public function __construct(private \Sentry\SentryBundle\Sentry $sentry)
  {
  }

  public function __invoke(): void
  {
      $this->sentry->configureIsolationScope(static function (\Sentry\State\IsolationScope $scope): void {
          $scope->setTag('feature', 'checkout');
      });

      $this->sentry->captureException($exception);
  }
  ```

  The `Sentry\ClientInterface` service is still available if you need the client.

- Delete any pre-warmed cache directories of non-debug environments (for example `rm -rf var/cache/prod`) after upgrading the packages and before running `bin/console cache:clear --env=prod` or `bin/console lint:container --env=prod`. A container compiled with 5.x still references the removed `Sentry\State\HubAdapter` class, so Symfony fails to boot the existing container with `Class "Sentry\State\HubAdapter" not found` until the stale cache directory is removed. Deployments that preserve `var/cache` across releases need to clear it as well.

- `Sentry\State\Scope` is now an abstract class without setters. `\Sentry\configureScope()` was renamed to `\Sentry\configureIsolationScope()`, `\Sentry\withScope()` was removed in favor of `\Sentry\withIsolationScope()`, and both pass a `Sentry\State\IsolationScope` to their callback, so update those calls and their type declarations.

- Messenger workers now default to `sentry.messenger.isolate_context_by_message: true`. Each message starts a new runtime context with the console command name and filtered command line. Users, tags and breadcrumbs set while handling a message stay with that message. The SDK flushes buffered logs and metrics when the message context ends.

  If a runtime context is already active, the bundle temporarily pushes a copy of its isolation scope. The existing context controls when buffered logs and metrics are flushed.

  Set `isolate_context_by_message` to `false` to keep the previous shared worker context. In that mode, messages share their scope, including breadcrumbs.

  ```yaml
  # config/packages/sentry.yaml
  sentry:
      messenger:
          isolate_context_by_message: false
  ```

- The scope of a request now starts empty. Data that is set with `\Sentry\configureIsolationScope()` before the request is handled, for example in `Kernel::boot()`, in the `boot()` method of a bundle or in the front controller, is no longer part of the events of that request. The same applies to Messenger messages with the new defaults. Set data that applies to every request or message on the global scope.

  ```php
  // Before
  \Sentry\configureScope(static function (\Sentry\State\Scope $scope): void {
      $scope->setTag('region', 'eu-west-1');
  });

  // After
  \Sentry\getGlobalScope()->setTag('region', 'eu-west-1');
  ```

- The PHP SDK removed the `Sentry\Monolog\Handler` class. Use the `Sentry\Monolog\LogsHandler` handler to send the records as Sentry logs, or the `Sentry\Monolog\LogToSentryIssueHandler` and `Sentry\Monolog\ExceptionToSentryIssueHandler` handlers to send them as Sentry issues. The constructors of these handlers and of `Sentry\Monolog\BreadcrumbHandler` no longer take a hub:

  ```yaml
  # config/packages/sentry.yaml

  services:
    Sentry\Monolog\LogToSentryIssueHandler:
      arguments:
        - !php/const Monolog\Logger::ERROR

  monolog:
    handlers:
      sentry:
        type: service
        id: Sentry\Monolog\LogToSentryIssueHandler
  ```

  The `sentry` handler type of the MonologBundle creates the removed `Sentry\Monolog\Handler` class, use the `service` handler type instead.

- Removed `Sentry\SentryBundle\Monolog\LogsHandler`. Use `Sentry\Monolog\LogsHandler` directly instead, which now accepts Monolog level constants, `Monolog\Level` enum values, PSR-3 log level strings, and `Sentry\Logs\LogLevel` instances (invalid levels now throw an exception instead of falling back to `INFO`). Because `Sentry\Monolog\LogsHandler` and `Sentry\Monolog\LogToSentryIssueHandler` skip records containing a `\Throwable` in `context['exception']`, pair them with `Sentry\Monolog\ExceptionToSentryIssueHandler` if you also want logged exceptions captured as Sentry issues.

- `buffer` handlers of the MonologBundle are now flushed before the scope of the request or command ends when they wrap a `Sentry\Monolog\LogToSentryIssueHandler` or `Sentry\Monolog\ExceptionToSentryIssueHandler` handler. Wrap each handler directly in its own `buffer` handler (rather than via a `group` handler) so `BufferFlushPass` can detect and flush it.

- Removed the `sentry.options.send_default_pii` option and the legacy data collection it controlled. The `sentry.options.data_collection` option now always decides which data is collected automatically, and a `null` value applies the default of every option instead of keeping the legacy options.

  If you already set `sentry.options.data_collection` to something other than `null`, `send_default_pii` was already ignored and your configuration keeps applying. You only have to remove `send_default_pii` from your configuration. The rest of this section is for applications where `data_collection` is missing or `null`.

  The defaults collect more data than `send_default_pii` did, with either value:

  - The IP address of the user and the user of the security token are set on the events, and the IP address is added to the transaction of the request.
  - Cookies, HTTP headers, URL query parameters and function arguments in stack frames are collected, and values whose name matches the built-in list of sensitive terms are replaced with `[Filtered]`. The same applies to the arguments and options in the `Full command` extra of console commands.
  - HTTP headers, cookies and bodies of the request and its response are attached to the transaction, and those of the requests sent with the HTTP client to their spans, along with the full URL.
  - The parameters of database queries are attached to the spans of the DBAL tracing.

  To restrict the collection to roughly what `send_default_pii: false` collected before, opt out of these categories:

  ```yaml
  # config/packages/sentry.yaml

  sentry:
    options:
      data_collection:
        user_info: false
        cookies:
          mode: off
        http_bodies: [incomingRequest]
        gen_ai:
          inputs: false
          outputs: false
        database_query_data: false
        queues: false
  ```

  The following changed along with it:

  - The values in request bodies are filtered like other collected data, bodies that cannot be parsed are sent as `[Filtered]`, and uploaded files are no longer added to the request data. The `always` value of the `sentry.options.max_request_body_size` option collects bodies up to 100,000 bytes instead of bodies of any size.
  - The `X-Forwarded-For` and `X-Real-IP` request headers are no longer filtered by default, and the `Cookie` and `Set-Cookie` headers are no longer part of the collected headers. To filter additional headers, add terms to the deny list, a header is filtered if its name contains one of the terms:

    ```yaml
    # config/packages/sentry.yaml

    sentry:
      options:
        data_collection:
          http_headers:
            request:
              mode: denyList
              terms: [x-tenant-id]
    ```

- The options below were removed from the configuration of the bundle, together with their attributes in the XML configuration. A configuration that still contains one of them fails when the container is built, with an `Unrecognized option` error for a removed option. The Flex recipe puts the configuration under `when@prod`, so make sure to build the container of that environment after the upgrade, for example with `php bin/console lint:container --env=prod`.

- Removed the `sentry.logger` option. Use the `sentry.options.logger` option instead.
- Removed the `sentry.options.context_lines` option. Use the `sentry.options.data_collection.frame_context_lines` option instead.
- Removed the `sentry.options.enable_logs` and `sentry.options.enable_metrics` options. Logs and metrics are sent whenever their APIs or handlers are used. To stop sending them, return `null` from the `sentry.options.before_send_log` or `sentry.options.before_send_metric` callback.
- Removed the `sentry.options.enable_tracing` option. Use the `sentry.options.traces_sample_rate` or `sentry.options.traces_sampler` options instead.
- Removed the `sentry.options.attach_metric_code_locations` option.
- Removed the `sentry.messenger.isolate_breadcrumbs_by_message` option. Each message already gets its own breadcrumbs with `sentry.messenger.isolate_context_by_message`, which is enabled by default.
- Removed the `sentry.options.before_send_metrics` option. Use the `sentry.options.before_send_metric` option to filter the metrics sent with `\Sentry\metrics()`.
- Removed the `sentry.options.spotlight_url` option. Set the URL of the Spotlight sidecar as value of the `sentry.options.spotlight` option instead, which now accepts a boolean or a URL. A URL with a path is used as it is, `/stream` is only appended to a URL without a path such as `http://localhost:8969`.
- Removed the `none` value of the `sentry.options.max_request_body_size` option. Use `never` instead.

- The `sentry.options.max_value_length` option now defaults to `null`, so the SDK no longer truncates serialized string values by default. Set it to `1024` to keep the previous limit or to another positive integer to choose a different limit.

- The `sentry.options.trace_ignore_status_codes` option now defaults to `[301, [305, 399], [401, 404]]`, matching the PHP SDK. The SDK skips transactions for incoming requests with HTTP status `301`, `305`–`399`, or `401`–`404` (inclusive). An explicit list replaces these defaults. Set it to an empty list to keep sending transactions for all status codes.

  ```yaml
  # config/packages/sentry.yaml

  sentry:
    options:
      trace_ignore_status_codes: []
  ```

- Traced cache pools now implement `Symfony\Contracts\Cache\NamespacedPoolInterface` only when the underlying pool supports namespaces. Check `$pool instanceof NamespacedPoolInterface` before calling `withSubNamespace()` on pools that can use different adapters.

- Error events get the name of the active transaction as their `transaction`, for example the one of the request or the console command, and otherwise the path of the request URL. Before, they only had a `transaction` when the `PATH_INFO` server variable was set.
- The span that was active when a log was recorded is sent as the `span_id` of the log instead of the `sentry.trace.parent_span_id` attribute. `sentry.options.before_send_log` callbacks that read the attribute have to use `Log::getSpanId()`, and searches or alerts in Sentry that filter on the attribute have to be changed.
- The `Sentry\Monolog\LogsHandler` handler replaces PSR-3 placeholders such as `{user}` with the matching values of the record context, so the body of the log changes from the template to the interpolated message. The template is sent as the `sentry.message.template` attribute and the values as `sentry.message.parameter.<name>` attributes.

- The services of the bundle take an instance of `Sentry\SentryBundle\Sentry` instead of `Sentry\State\HubInterface` as constructor argument. This applies to the listeners in the `Sentry\SentryBundle\EventListener` namespace, to `Sentry\SentryBundle\Tracing\Twig\TwigTracingExtension` and to `Sentry\SentryBundle\Command\SentryTestCommand`, where the argument is no longer optional. If you register or decorate one of these classes yourself, pass the `Sentry\SentryBundle\Sentry` service to it.
- The constructor of `Sentry\SentryBundle\Tracing\Doctrine\DBAL\TracingDriverMiddleware` now requires an instance of `Sentry\SentryBundle\Tracing\Doctrine\DBAL\TracingDriverConnectionFactoryInterface`.
- The `$isolateBreadcrumbsByMessage` argument was removed from the constructor of `Sentry\SentryBundle\EventListener\MessengerListener`, which is now `__construct(Sentry $sentry, bool $captureSoftFails = true, bool $isolateContextByMessage = true, ?ConsoleListener $consoleListener = null)`. If you create the listener yourself, remove that argument. Passing three booleans now fails with a `TypeError`, because the fourth argument expects a `ConsoleListener`. Passing two booleans does not fail, but the second one now enables or disables `isolate_context_by_message` instead of breadcrumb isolation.
- The constructor of `Sentry\SentryBundle\Twig\SentryExtension` no longer accepts a hub, and the deprecated `sentry_w3c_trace_meta` Twig function and `Sentry\SentryBundle\Twig\SentryExtension::getW3CTraceMeta()` method were removed.
- Removed the legacy `Sentry\SentryBundle\EventListener\ConsoleCommandListener` service alias; use `Sentry\SentryBundle\EventListener\ConsoleListener` instead.
- `Sentry\SentryBundle\Command\SentryTestCommand` and `Sentry\SentryBundle\EventListener\ConsoleListener` are now `final`.

- The [PHP SDK upgrade guide](https://github.com/getsentry/sentry-php/blob/master/UPGRADE-5.0.md) has the complete list of the changes to the APIs of the PHP SDK. These are the ones Symfony applications run into most often:

  - `SentrySdk::getCurrentHub()` and `Sentry\State\HubAdapter` were removed. Use the `\Sentry\...()` functions or `SentrySdk::getClient()`.
  - `getClient()` never returns `null`. When no client is configured it returns a `Sentry\NoOpClient`.
  - `Scope::addGlobalEventProcessor()` was removed. Use `SentrySdk::getGlobalScope()->addEventProcessor()`. Event processors only run for error events and transactions, no longer for check-ins, logs and metrics. Use the `sentry.options.before_send_check_in`, `sentry.options.before_send_log` and `sentry.options.before_send_metric` options for those.
  - `\Sentry\traceMetrics()` was removed. Use `\Sentry\metrics()`, which returns the class that was called `TraceMetrics` before. The old Metrics API it returned before was removed.
  - `\Sentry\getW3CTraceparent()` was removed. Use `\Sentry\getTraceparent()`.
  - The `segment` of the user was removed. A `segment` key passed to `setUser()` is stored as user metadata instead, use a tag or a context for it.
