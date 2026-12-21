<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\DependencyInjection;

use Composer\InstalledVersions;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Monolog\Handler\AbstractHandler;
use Sentry\Client;
use Sentry\ClientBuilder;
use Sentry\Integration\IntegrationInterface;
use Sentry\Integration\RequestFetcherInterface;
use Sentry\Integration\RequestIntegration;
use Sentry\Options;
use Sentry\SentryBundle\EventListener\ConsoleListener;
use Sentry\SentryBundle\EventListener\ErrorListener;
use Sentry\SentryBundle\EventListener\LoginListener;
use Sentry\SentryBundle\EventListener\MessengerListener;
use Sentry\SentryBundle\EventListener\SchedulerListener;
use Sentry\SentryBundle\EventListener\TracingConsoleListener;
use Sentry\SentryBundle\EventListener\TracingRequestListener;
use Sentry\SentryBundle\EventListener\TracingSubRequestListener;
use Sentry\SentryBundle\Integration\IntegrationConfigurator;
use Sentry\SentryBundle\Monolog\CapturedExceptionTracker;
use Sentry\SentryBundle\Monolog\PhpErrorHandler;
use Sentry\SentryBundle\Monolog\UncaughtExceptionHandler;
use Sentry\SentryBundle\Sentry;
use Sentry\SentryBundle\SentryBundle;
use Sentry\SentryBundle\Tracing\Doctrine\DBAL\ConnectionConfigurator;
use Sentry\SentryBundle\Tracing\Doctrine\DBAL\TracingDriverMiddleware;
use Sentry\SentryBundle\Tracing\Messenger\TracingMiddleware;
use Sentry\SentryBundle\Tracing\Twig\TwigTracingExtension;
use Sentry\Serializer\RepresentationSerializer;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpKernel\DependencyInjection\ConfigurableExtension;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class SentryExtension extends ConfigurableExtension
{
    public const MONOLOG_PHP_ERROR_HANDLER_SERVICE_ID = 'sentry.monolog.php_error_handler';

    public const MONOLOG_UNCAUGHT_EXCEPTION_HANDLER_SERVICE_ID = 'sentry.monolog.uncaught_exception_handler';

    public const MONOLOG_CAPTURED_EXCEPTION_TRACKER_SERVICE_ID = 'sentry.monolog.captured_exception_tracker';

    /**
     * {@inheritdoc}
     */
    public function getXsdValidationBasePath(): string
    {
        return __DIR__ . '/../Resources/config/schema';
    }

    /**
     * {@inheritdoc}
     */
    public function getNamespace(): string
    {
        return 'https://sentry.io/schema/dic/sentry-symfony';
    }

    /**
     * {@inheritdoc}
     *
     * @param array<array-key, mixed> $mergedConfig
     */
    protected function loadInternal(array $mergedConfig, ContainerBuilder $container): void
    {
        $loader = new Loader\YamlFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.yaml');

        if (!$container->hasParameter('env(SENTRY_RELEASE)')) {
            $container->setParameter('env(SENTRY_RELEASE)', self::getRootPackageVersion());
        }

        // Remove Twig extension service if Twig is not installed to avoid autoloading failures on Symfony 8
        if (!class_exists(\Twig\Extension\AbstractExtension::class)) {
            $container->removeDefinition(\Sentry\SentryBundle\Twig\SentryExtension::class);
        }

        $this->registerConfiguration($container, $mergedConfig);
        $this->registerErrorListenerConfiguration($container, $mergedConfig);
        $this->registerMonologHandlerConfiguration($container, $mergedConfig);

        /** @var array<string, mixed> $messengerConfig */
        $messengerConfig = $mergedConfig['messenger'];

        $this->registerMessengerListenerConfiguration($container, $messengerConfig);
        $this->registerSchedulerListenerConfiguration($container, $mergedConfig);

        /** @var array<string, mixed> $tracingConfig */
        $tracingConfig = $mergedConfig['tracing'];

        $this->registerTracingConfiguration($container, $tracingConfig);
        $this->registerDbalTracingConfiguration($container, $tracingConfig);
        $this->registerTwigTracingConfiguration($container, $tracingConfig);
        $this->registerCacheTracingConfiguration($container, $tracingConfig);
        $this->registerHttpClientTracingConfiguration($container, $tracingConfig);
        $this->registerMessengerTracingConfiguration($container, $tracingConfig);

        if (!interface_exists(TokenStorageInterface::class)) {
            $container->removeDefinition(LoginListener::class);
        }
    }

    /**
     * Returns the version of the root package, with the short commit hash
     * appended if the version is not a tagged one (e.g. `dev-main@1a2b3c4`),
     * so that releases deployed from a branch can be told apart.
     */
    private static function getRootPackageVersion(): string
    {
        $rootPackage = InstalledVersions::getRootPackage();

        return self::formatReleaseVersion($rootPackage['pretty_version'], $rootPackage['reference']);
    }

    /**
     * Appends the short commit hash to the given version unless it is a tagged
     * one. The pattern is anchored at both ends so that branch aliases and
     * version-like branch names (e.g. `1.0.x-dev`) are not considered tagged.
     */
    private static function formatReleaseVersion(string $version, ?string $reference): string
    {
        if (1 === preg_match('/^v?(\d+\.)+\d+(-(alpha|beta|RC)[.-]?\d*)?$/i', $version)) {
            return $version;
        }

        if (null === $reference || '' === $reference) {
            return $version;
        }

        return $version . '@' . substr($reference, 0, 7);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerConfiguration(ContainerBuilder $container, array $config): void
    {
        /** @var array<string, mixed> $options */
        $options = $config['options'];

        if (\array_key_exists('dsn', $config)) {
            $options['dsn'] = $config['dsn'];
        }

        if (\is_array($options) && [] === ($options['prefixes'] ?? [])) {
            $includePath = (new Definition('array'))
                ->setFactory('explode')
                ->setArguments([
                    (new Definition('string'))->setFactory('constant')->setArguments(['PATH_SEPARATOR']),
                    (new Definition('string'))->setFactory('get_include_path'),
                ]);

            $options['prefixes'] = (new Definition('array'))
                ->setFactory('array_merge')
                ->setArguments([
                    ['%kernel.project_dir%'],
                    (new Definition('array'))->setFactory('array_filter')->setArguments([$includePath]),
                ]);
        }

        if (!$container->hasParameter('kernel.build_dir')) {
            $options['in_app_exclude'] = array_filter($options['in_app_exclude'], static function (string $value): bool {
                return '%kernel.build_dir%' !== $value;
            });
        }

        if (\is_string($options['logger'] ?? null)) {
            $options['logger'] = new Reference($options['logger']);
        }

        if (\is_string($options['traces_sampler'] ?? null)) {
            $options['traces_sampler'] = new Reference($options['traces_sampler']);
        }

        if (\is_array($options) && \is_string($options['profiles_sampler'] ?? null)) {
            $options['profiles_sampler'] = new Reference($options['profiles_sampler']);
        }

        if (\is_string($options['profiler_factory'] ?? null)) {
            $options['profiler_factory'] = new Reference($options['profiler_factory']);
        }

        if (\is_string($options['before_send'] ?? null)) {
            $options['before_send'] = new Reference($options['before_send']);
        }

        if (\is_string($options['before_send_transaction'] ?? null)) {
            $options['before_send_transaction'] = new Reference($options['before_send_transaction']);
        }

        if (\is_string($options['before_send_check_in'] ?? null)) {
            $options['before_send_check_in'] = new Reference($options['before_send_check_in']);
        }

        if (\is_string($options['before_send_log'] ?? null)) {
            $options['before_send_log'] = new Reference($options['before_send_log']);
        }

        if (\is_string($options['before_breadcrumb'] ?? null)) {
            $options['before_breadcrumb'] = new Reference($options['before_breadcrumb']);
        }

        if (\is_string($options['before_send_metric'] ?? null)) {
            $options['before_send_metric'] = new Reference($options['before_send_metric']);
        }

        if (isset($options['class_serializers'])) {
            /** @var array<string, string> $classSerializers */
            $classSerializers = $options['class_serializers'];
            $options['class_serializers'] = array_map(static function (string $value): Reference {
                return new Reference($value);
            }, $classSerializers);
        }

        if (\is_string($options['transport'] ?? null)) {
            $options['transport'] = new Reference($options['transport']);
        }

        if (\is_string($options['http_client'] ?? null)) {
            $options['http_client'] = new Reference($options['http_client']);
        }

        if (\is_string($options['integrations']) && '' !== $options['integrations']) {
            $container->getDefinition(IntegrationConfigurator::class)
                ->setArgument(0, new Reference($options['integrations']))
                ->setArgument(1, $config['register_error_handler']);
        } else {
            $integrations = \is_array($options['integrations']) ? $options['integrations'] : [];

            $container->getDefinition(IntegrationConfigurator::class)
                ->setArgument(0, $this->configureIntegrationsOption($integrations, $config))
                ->setArgument(1, $config['register_error_handler']);
        }
        $options['integrations'] = new Reference(IntegrationConfigurator::class);

        $container
            ->register('sentry.client.options', Options::class)
            ->setPublic(false)
            ->setArgument(0, $options);

        $representationSerializerDefinition = (new Definition(RepresentationSerializer::class))
            ->setPublic(false)
            ->setArgument(0, new Reference('sentry.client.options'));

        $clientBuilderDefinition = (new Definition(ClientBuilder::class))
            ->setArgument(0, new Reference('sentry.client.options'))
            ->addMethodCall('setSdkIdentifier', [SentryBundle::SDK_IDENTIFIER])
            ->addMethodCall('setSdkVersion', [SentryBundle::SDK_VERSION])
            ->addMethodCall('setRepresentationSerializer', [$representationSerializerDefinition]);

        $container
            ->setDefinition('sentry.client', new Definition(Client::class))
            ->setPublic(false)
            ->setFactory([$clientBuilderDefinition, 'getClient']);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerErrorListenerConfiguration(ContainerBuilder $container, array $config): void
    {
        if (!$config['register_error_listener']) {
            $container->removeDefinition(ErrorListener::class);
        }

        $container->getDefinition(ConsoleListener::class)->setArgument(1, $config['register_error_listener']);
    }

    /**
     * The handlers are pushed to the loggers of the channels Symfony reports errors to by MonologErrorReportingPass.
     *
     * @param array<string, mixed> $config
     */
    private function registerMonologHandlerConfiguration(ContainerBuilder $container, array $config): void
    {
        if (!$config['register_monolog_handler']) {
            return;
        }

        // Monolog is an optional dependency: without it, errors keep being reported by the error listener and the
        // error handler of the SDK, as configured by the "register_error_listener" and "register_error_handler" options
        if (!class_exists(AbstractHandler::class)) {
            return;
        }

        /** @var array{capture_soft_fails: bool} $messengerConfig */
        $messengerConfig = $config['messenger'];

        $container->register(self::MONOLOG_CAPTURED_EXCEPTION_TRACKER_SERVICE_ID, CapturedExceptionTracker::class)
            ->setPublic(false);

        $tracker = new Reference(self::MONOLOG_CAPTURED_EXCEPTION_TRACKER_SERVICE_ID);

        $container
            ->register(self::MONOLOG_PHP_ERROR_HANDLER_SERVICE_ID, PhpErrorHandler::class)
            ->setPublic(false)
            // Whether silenced errors bubble is decided by MonologErrorReportingPass, depending on the scream mode
            ->setArguments([new Reference(Sentry::class), $tracker, true]);

        $container
            ->register(self::MONOLOG_UNCAUGHT_EXCEPTION_HANDLER_SERVICE_ID, UncaughtExceptionHandler::class)
            ->setPublic(false)
            ->setArguments([new Reference(Sentry::class), $tracker, $messengerConfig['capture_soft_fails']]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerMessengerListenerConfiguration(ContainerBuilder $container, array $config): void
    {
        if (!$this->isConfigEnabled($container, $config)) {
            $container->removeDefinition(MessengerListener::class);

            return;
        }

        $container->getDefinition(MessengerListener::class)
            ->setArgument(1, $config['capture_soft_fails'])
            ->setArgument(2, $config['isolate_context_by_message'])
            ->setArgument(3, new Reference(ConsoleListener::class));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerMessengerTracingConfiguration(ContainerBuilder $container, array $config): void
    {
        /** @var array{enabled: bool} $messengerConfig */
        $messengerConfig = $config['messenger'];
        $isConfigEnabled = $this->isConfigEnabled($container, $config)
            && $this->isConfigEnabled($container, $messengerConfig);

        if ($isConfigEnabled && !interface_exists(MessageBusInterface::class)) {
            throw new \LogicException('Messenger tracing support cannot be enabled because the symfony/messenger Composer package is not installed.');
        }

        if (!$container->hasDefinition(MessengerListener::class)) {
            if ($isConfigEnabled) {
                throw new \LogicException('Messenger tracing support cannot be enabled because the Messenger integration is disabled. Enable the "sentry.messenger" option.');
            }

            return;
        }

        if (!$isConfigEnabled) {
            $container->getDefinition(MessengerListener::class)->setArgument(4, false);

            return;
        }

        // The tracing `enabled` node can be an env var, which is resolved when the listener and the middleware run
        $container->getDefinition(MessengerListener::class)->setArgument(4, $config['enabled']);

        $container->register(TracingMiddleware::class, TracingMiddleware::class)
            ->setArguments([
                new Reference(Sentry::class),
                $config['enabled'],
                new Reference('messenger.senders_locator', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
            ])
            ->addTag('kernel.event_listener', ['event' => SendMessageToTransportsEvent::class, 'method' => 'handleSendMessageToTransportsEvent']);
    }

    /**
     * @param array<string, mixed> $mergedConfig
     */
    private function registerSchedulerListenerConfiguration(ContainerBuilder $container, array $mergedConfig): void
    {
        /** @var array{enabled: bool, excluded_messages: string[]} $config */
        $config = $mergedConfig['scheduler'];

        if (!$this->isConfigEnabled($container, $config)) {
            $container->removeDefinition(SchedulerListener::class);

            return;
        }

        if (!class_exists(PreRunEvent::class)) {
            throw new \LogicException('Scheduler cron monitoring cannot be enabled because the symfony/scheduler Composer package (6.4 or newer) is not installed.');
        }

        $container->getDefinition(SchedulerListener::class)->setArgument(2, $config['excluded_messages']);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerTracingConfiguration(ContainerBuilder $container, array $config): void
    {
        /** @var bool|string $tracingEnabled */
        $tracingEnabled = $config['enabled'];

        $container->setParameter('sentry.tracing.enabled', $tracingEnabled);

        // If an env placeholder is used here, it will resolve to true. Only an explicit
        // 'false' will remove the definition
        if (!$this->isConfigEnabled($container, $config)) {
            $container->removeDefinition(TracingRequestListener::class);
            $container->removeDefinition(TracingSubRequestListener::class);
            $container->removeDefinition(TracingConsoleListener::class);

            return;
        }

        /** @var array{excluded_commands: string[]} $consoleConfig */
        $consoleConfig = $config['console'];

        $container->getDefinition(TracingConsoleListener::class)->replaceArgument(1, $consoleConfig['excluded_commands']);

        foreach ([TracingRequestListener::class, TracingSubRequestListener::class, TracingConsoleListener::class] as $listener) {
            $container->getDefinition($listener)->setArgument('$enabled', $config['enabled']);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerDbalTracingConfiguration(ContainerBuilder $container, array $config): void
    {
        /** @var array{connections: string[], ignore_prepare_spans: bool} $dbalConfig */
        $dbalConfig = $config['dbal'];
        $isConfigEnabled = $this->isConfigEnabled($container, $config)
            && $this->isConfigEnabled($container, $dbalConfig);

        if ($isConfigEnabled && !class_exists(DoctrineBundle::class)) {
            throw new \LogicException('DBAL tracing support cannot be enabled because the doctrine/doctrine-bundle Composer package is not installed.');
        }

        $container->setParameter('sentry.tracing.dbal.enabled', $isConfigEnabled);
        $container->setParameter('sentry.tracing.dbal.connections', $isConfigEnabled ? $dbalConfig['connections'] : []);

        $factoryServiceId = 'sentry.tracing.dbal.connection_factory';
        if ($container->hasDefinition($factoryServiceId)) {
            $ignorePrepareSpans = $isConfigEnabled ? $dbalConfig['ignore_prepare_spans'] : false;
            $factoryClass = \Sentry\SentryBundle\Tracing\Doctrine\DBAL\TracingDriverConnectionFactoryForV2V3::class;

            // On Symfony 8+, the container validates FQCN-like service IDs at compile time. Classes provided
            // via aliases.php aren’t considered during this check, so FQCN IDs without loadable classes fail
            if (class_exists(\Doctrine\DBAL\Result::class) && !interface_exists(\Doctrine\DBAL\VersionAwarePlatformDriver::class)) {
                $factoryClass = \Sentry\SentryBundle\Tracing\Doctrine\DBAL\TracingDriverConnectionFactoryForV4::class;
            }

            $container->getDefinition($factoryServiceId)
                ->setClass($factoryClass)
                ->setArgument(1, $ignorePrepareSpans);
        }

        if (!$isConfigEnabled) {
            $container->removeDefinition(ConnectionConfigurator::class);
            $container->removeDefinition(TracingDriverMiddleware::class);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerTwigTracingConfiguration(ContainerBuilder $container, array $config): void
    {
        /** @var array<string, mixed> $twigConfig */
        $twigConfig = $config['twig'];
        $isConfigEnabled = $this->isConfigEnabled($container, $config)
            && $this->isConfigEnabled($container, $twigConfig);

        if ($isConfigEnabled && !class_exists(TwigBundle::class)) {
            throw new \LogicException('Twig tracing support cannot be enabled because the symfony/twig-bundle Composer package is not installed.');
        }

        if (!$isConfigEnabled) {
            $container->removeDefinition(TwigTracingExtension::class);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerCacheTracingConfiguration(ContainerBuilder $container, array $config): void
    {
        /** @var array<string, mixed> $cacheConfig */
        $cacheConfig = $config['cache'];
        $isConfigEnabled = $this->isConfigEnabled($container, $config)
            && $this->isConfigEnabled($container, $cacheConfig);

        if ($isConfigEnabled && !class_exists(CacheItem::class)) {
            throw new \LogicException('Cache tracing support cannot be enabled because the symfony/cache Composer package is not installed.');
        }

        $container->setParameter('sentry.tracing.cache.enabled', $isConfigEnabled);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function registerHttpClientTracingConfiguration(ContainerBuilder $container, array $config): void
    {
        /** @var array<string, mixed> $httpClientConfig */
        $httpClientConfig = $config['http_client'];
        $isConfigEnabled = $this->isConfigEnabled($container, $config)
            && $this->isConfigEnabled($container, $httpClientConfig);

        if ($isConfigEnabled && !class_exists(HttpClient::class)) {
            throw new \LogicException('Http client tracing support cannot be enabled because the symfony/http-client Composer package is not installed.');
        }

        $container->setParameter('sentry.tracing.http_client.enabled', $isConfigEnabled);
    }

    /**
     * @param string[]             $integrations
     * @param array<string, mixed> $config
     *
     * @return array<Reference|Definition>
     */
    private function configureIntegrationsOption(array $integrations, array $config): array
    {
        $integrations = array_map(static function (string $value): Reference {
            return new Reference($value);
        }, $integrations);

        /** @var array{default_integrations?: bool} $options */
        $options = $config['options'];

        $integrations = $this->configureRequestIntegration($integrations, $options['default_integrations'] ?? true);

        return $integrations;
    }

    /**
     * @param array<Reference|Definition> $integrations
     *
     * @return array<Reference|Definition>
     */
    private function configureRequestIntegration(array $integrations, bool $useDefaultIntegrations): array
    {
        if ($useDefaultIntegrations && !$this->isIntegrationEnabled(RequestIntegration::class, $integrations)) {
            $integrations[] = new Definition(RequestIntegration::class, [new Reference(RequestFetcherInterface::class)]);
        }

        return $integrations;
    }

    /**
     * @param class-string<IntegrationInterface> $integrationClass
     * @param array<Reference|Definition>        $integrations
     */
    private function isIntegrationEnabled(string $integrationClass, array $integrations): bool
    {
        foreach ($integrations as $integration) {
            if ($integration instanceof Reference && $integrationClass === (string) $integration) {
                return true;
            }

            if ($integration instanceof Definition && $integrationClass === $integration->getClass()) {
                return true;
            }
        }

        return false;
    }
}
