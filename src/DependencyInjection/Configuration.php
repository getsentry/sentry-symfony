<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\DependencyInjection;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Sentry\DataCollection\HttpMessageType;
use Sentry\DataCollection\KeyValueCollectionBehavior;
use Sentry\SentryBundle\DependencyInjection\Config\NullableFloatNodeDefinition;
use Sentry\SentryBundle\ErrorTypesParser;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeParentInterface;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Messenger\MessageBusInterface;

final class Configuration implements ConfigurationInterface
{
    /**
     * {@inheritdoc}
     *
     * @phpstan-return TreeBuilder<'array'>
     */
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('sentry');

        /** @phpstan-var ArrayNodeDefinition<NodeParentInterface|null> $rootNode */
        $rootNode = $treeBuilder->getRootNode();

        $inAppExcludes = [
            '%kernel.cache_dir%',
            '%kernel.project_dir%/vendor',
        ];

        if (Kernel::VERSION_ID >= 50200) {
            $inAppExcludes[] = '%kernel.build_dir%';
        }

        // @phpstan-ignore-next-line
        $rootNode
            ->children()
                ->scalarNode('dsn')
                    ->info('If this value is not provided, the SDK will try to read it from the SENTRY_DSN environment variable. If that variable also does not exist, the SDK will not send any events.')
                ->end()
                ->booleanNode('register_error_listener')->defaultTrue()->end()
                ->booleanNode('register_error_handler')->defaultTrue()->end()
                ->booleanNode('register_monolog_handler')
                    ->info('EXPERIMENT: automatically push a Sentry handler onto every Monolog channel (requires MonologBundle).')
                    ->defaultFalse()
                ->end()
                ->arrayNode('options')
                    ->addDefaultsIfNotSet()
                    ->fixXmlConfig('integration')
                    ->fixXmlConfig('trace_propagation_target')
                    ->fixXmlConfig('tag')
                    ->fixXmlConfig('class_serializer')
                    ->fixXmlConfig('ignore_exception')
                    ->fixXmlConfig('ignore_transaction')
                    ->fixXmlConfig('trace_ignore_status_code')
                    ->fixXmlConfig('prefix', 'prefixes')
                    ->children()
                        ->variableNode('integrations')
                            ->defaultValue([])
                        ->end()
                        ->booleanNode('default_integrations')->end()
                        ->arrayNode('prefixes')
                            ->info('The prefixes to strip from the file paths of stack frames. If empty or not set, defaults to the project directory followed by the entries of the PHP include path.')
                            ->scalarPrototype()->end()
                        ->end()
                        ->floatNode('sample_rate')
                            ->min(0.0)
                            ->max(1.0)
                            ->info('The sampling factor to apply to events. A value of 0 will deny sending any event, and a value of 1 will send all events.')
                        ->end()
                        ->append(
                            (new NullableFloatNodeDefinition('traces_sample_rate'))
                                ->min(0.0)
                                ->max(1.0)
                                ->info('The sampling factor to apply to transactions. A value of 0 will deny sending any transaction, and a value of 1 will send all transactions. A value of null disables tracing unless "traces_sampler" is set.')
                        )
                        ->scalarNode('traces_sampler')->end()
                        ->append(
                            (new NullableFloatNodeDefinition('profiles_sample_rate'))
                                ->min(0.0)
                                ->max(1.0)
                                ->info('The sampling factor to apply to profiles. A value of 0 will deny sending any profiles, and a value of 1 will send all profiles. Profiles are sampled in relation to traces_sample_rate')
                        )
                        ->scalarNode('profiles_sampler')->end()
                        ->append(
                            (new NullableFloatNodeDefinition('profile_session_sample_rate'))
                                ->min(0.0)
                                ->max(1.0)
                                ->info('The sampling factor to apply to continuous profiling sessions. A value of 0 disables continuous profiling, and a value of 1 profiles every session.')
                        )
                        ->enumNode('profile_lifecycle')
                            ->values(['manual', 'trace'])
                            ->info('Whether the continuous profiler is started and stopped manually ("manual") or runs while a sampled transaction is active ("trace").')
                        ->end()
                        ->scalarNode('profiler_factory')->end()
                        ->variableNode('log_flush_threshold')->defaultNull()->end()
                        ->variableNode('metric_flush_threshold')->defaultNull()->end()
                        ->booleanNode('attach_stacktrace')->end()
                        ->scalarNode('environment')
                            ->cannotBeEmpty()
                            ->defaultValue('%kernel.environment%')
                        ->end()
                        ->scalarNode('logger')
                            ->info('The service ID of the PSR-3 logger used to log messages coming from the SDK client. Be aware that setting the same logger of the application may create a circular loop when an event fails to be sent.')
                        ->end()
                        ->scalarNode('spotlight')
                            ->info('Whether to send the events to Spotlight, or the URL of the Spotlight sidecar to send them to.')
                            ->validate()
                                ->ifTrue(static function ($value): bool {
                                    return !\is_bool($value) && !\is_string($value);
                                })
                                ->thenInvalid('Invalid configuration for path "sentry.options.spotlight": the value must be a boolean or the URL of the Spotlight sidecar.')
                            ->end()
                        ->end()
                        ->scalarNode('release')
                            ->cannotBeEmpty()
                            ->defaultValue('%env(default::SENTRY_RELEASE)%')
                        ->end()
                        ->integerNode('org_id')->end()
                        ->scalarNode('server_name')->end()
                        ->arrayNode('ignore_exceptions')
                            ->scalarPrototype()->end()
                            ->beforeNormalization()->castToArray()->end()
                        ->end()
                        ->arrayNode('ignore_transactions')
                            ->scalarPrototype()->end()
                            ->beforeNormalization()->castToArray()->end()
                        ->end()
                        ->arrayNode('trace_ignore_status_codes')
                            ->info('The HTTP status codes of incoming requests whose transactions are not sent. Each entry is either a single status code (e.g. 404) or an inclusive range (e.g. [500, 599]). Set it to an empty list to send the transactions of all status codes.')
                            ->defaultValue([301, [305, 399], [401, 404]])
                            ->beforeNormalization()
                                ->always(static function ($value): array {
                                    if (!\is_array($value)) {
                                        $value = [$value];
                                    }

                                    // XML config values are strings, e.g. "404"
                                    return array_map(static function ($statusCode) {
                                        if (\is_string($statusCode) && ctype_digit($statusCode)) {
                                            return (int) $statusCode;
                                        }

                                        return $statusCode;
                                    }, $value);
                                })
                            ->end()
                            ->variablePrototype()->end()
                            ->validate()
                                ->ifTrue(static function (array $value): bool {
                                    foreach ($value as $statusCode) {
                                        if (\is_int($statusCode)) {
                                            continue;
                                        }

                                        if (!\is_array($statusCode) || [0, 1] !== array_keys($statusCode) || !\is_int($statusCode[0]) || !\is_int($statusCode[1]) || $statusCode[0] > $statusCode[1]) {
                                            return true;
                                        }
                                    }

                                    return false;
                                })
                                ->thenInvalid('Invalid configuration for path "sentry.options.trace_ignore_status_codes": each entry must be a status code (e.g. 404) or an inclusive range (e.g. [500, 599]).')
                            ->end()
                        ->end()
                        ->scalarNode('before_send')->end()
                        ->scalarNode('before_send_transaction')->end()
                        ->scalarNode('before_send_check_in')->end()
                        ->scalarNode('before_send_log')->end()
                        ->scalarNode('before_send_metric')->end()
                        ->variableNode('trace_propagation_targets')->end()
                        ->booleanNode('strict_trace_continuation')->end()
                        ->arrayNode('tags')
                            ->useAttributeAsKey('name')
                            ->normalizeKeys(false)
                            ->scalarPrototype()->end()
                        ->end()
                        ->scalarNode('error_types')
                            ->beforeNormalization()
                                ->always(\Closure::fromCallable([ErrorTypesParser::class, 'parse']))
                            ->end()
                        ->end()
                        ->integerNode('max_breadcrumbs')->min(0)->end()
                        ->variableNode('max_breadth')->end()
                        ->variableNode('max_value_length')
                            ->info('The maximum length of serialized string values in characters. Set a positive integer or null for no limit.')
                        ->end()
                        ->booleanNode('send_client_reports')->end()
                        ->variableNode('before_breadcrumb')->end()
                        ->arrayNode('in_app_exclude')
                            ->scalarPrototype()->end()
                            ->beforeNormalization()->castToArray()->end()
                            ->defaultValue($inAppExcludes)
                        ->end()
                        ->arrayNode('in_app_include')
                            ->scalarPrototype()->end()
                            ->beforeNormalization()->castToArray()->end()
                        ->end()
                        ->append($this->createDataCollectionNode())
                        ->scalarNode('transport')->end()
                        ->scalarNode('http_client')->end()
                        ->scalarNode('http_proxy')->end()
                        ->scalarNode('http_proxy_authentication')->end()
                        ->floatNode('http_connect_timeout')
                            ->min(0)
                            ->info('The maximum number of seconds to wait while trying to connect to a server. It works only when using the default transport.')
                        ->end()
                        ->floatNode('http_timeout')
                            ->min(0)
                            ->info('The maximum execution time for the request+response as a whole. It works only when using the default transport.')
                        ->end()
                        ->booleanNode('http_ssl_verify_peer')->end()
                        ->booleanNode('http_ssl_native_ca')->end()
                        ->booleanNode('http_compression')->end()
                        ->booleanNode('http_enable_curl_share_handle')->end()
                        ->booleanNode('capture_silenced_errors')->end()
                        ->enumNode('max_request_body_size')
                            ->values([
                                'never',
                                'small',
                                'medium',
                                'always',
                            ])
                        ->end()
                        ->arrayNode('class_serializers')
                            ->useAttributeAsKey('class')
                            ->normalizeKeys(false)
                            ->scalarPrototype()->end()
                        ->end()
                    ->end()
                ->end()
            ->end();

        $this->addMessengerSection($rootNode);
        $this->addSchedulerSection($rootNode);
        $this->addDistributedTracingSection($rootNode);

        return $treeBuilder;
    }

    /**
     * @phpstan-return ArrayNodeDefinition<null>
     */
    private function createDataCollectionNode(): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('data_collection');

        // @phpstan-ignore-next-line
        $node
            ->info('Configures the data that is collected automatically. An empty array or null applies the default of every option, null does so even if an earlier config file set some of them.')
            // A null value is unset after merging, which restores the default of every option
            // even if an earlier config file set some of them. The false value is only used internally for this.
            ->treatNullLike(false)
            ->canBeUnset()
            ->beforeNormalization()
                ->ifTrue(static function ($value): bool {
                    return false === $value;
                })
                ->thenInvalid('Invalid configuration for path "sentry.options.data_collection": the value %s is not supported, use null to apply the defaults.')
            ->end()
            ->fixXmlConfig('http_body', 'http_bodies')
            ->children()
                ->booleanNode('user_info')->end()
                ->append($this->createKeyValueCollectionNode('cookies'))
                ->arrayNode('http_headers')
                    ->beforeNormalization()
                        // Expand the shorthand that applies the same behavior to requests and responses
                        ->ifTrue(static function ($value): bool {
                            return null === $value || (\is_array($value) && !\array_key_exists('request', $value) && !\array_key_exists('response', $value));
                        })
                        ->then(static function (?array $value): array {
                            return [
                                'request' => $value ?? [],
                                'response' => $value ?? [],
                            ];
                        })
                    ->end()
                    ->children()
                        ->append($this->createKeyValueCollectionNode('request'))
                        ->append($this->createKeyValueCollectionNode('response'))
                    ->end()
                ->end()
                ->arrayNode('http_bodies')
                    ->info('The body types to collect. All body types are collected if omitted, an empty list collects none.')
                    ->performNoDeepMerging()
                    ->defaultValue(HttpMessageType::TYPES)
                    ->enumPrototype()->values(HttpMessageType::TYPES)->end()
                ->end()
                ->append($this->createKeyValueCollectionNode('url_query_params'))
                ->arrayNode('gen_ai')
                    ->children()
                        ->booleanNode('inputs')->end()
                        ->booleanNode('outputs')->end()
                    ->end()
                ->end()
                ->booleanNode('database_query_data')->end()
                ->booleanNode('queues')->end()
                ->append(
                    $this->createKeyValueCollectionNode('stack_frame_variables')
                        ->treatTrueLike(['mode' => KeyValueCollectionBehavior::MODE_DENY_LIST])
                        ->treatFalseLike(['mode' => KeyValueCollectionBehavior::MODE_OFF])
                )
                ->integerNode('frame_context_lines')->min(0)->end()
            ->end();

        return $node;
    }

    /**
     * @phpstan-return ArrayNodeDefinition<null>
     */
    private function createKeyValueCollectionNode(string $name): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition($name);

        // @phpstan-ignore-next-line
        $node
            ->fixXmlConfig('term')
            ->children()
                ->enumNode('mode')
                    ->values([
                        KeyValueCollectionBehavior::MODE_OFF,
                        KeyValueCollectionBehavior::MODE_DENY_LIST,
                        KeyValueCollectionBehavior::MODE_ALLOW_LIST,
                    ])
                ->end()
                ->arrayNode('terms')
                    ->performNoDeepMerging()
                    ->scalarPrototype()
                        // The SDK ignores the whole behavior if a term is not a string
                        ->validate()
                            ->ifTrue(static function ($value): bool {
                                return !\is_string($value);
                            })
                            ->thenInvalid('Expected a string, but got %s.')
                        ->end()
                    ->end()
                ->end()
            ->end();

        return $node;
    }

    /**
     * @phpstan-param ArrayNodeDefinition<NodeParentInterface|null> $rootNode
     */
    private function addMessengerSection(ArrayNodeDefinition $rootNode): void
    {
        // @phpstan-ignore-next-line
        $rootNode
            ->children()
                ->arrayNode('messenger')
                    ->info('Captures errors of Messenger workers and adds the current trace to messages sent to async transports. Workers running version 6.0 or older of this bundle cannot decode these messages, so update all workers before the applications that send messages.')
                    ->{interface_exists(MessageBusInterface::class) ? 'canBeDisabled' : 'canBeEnabled'}()
                    ->children()
                        ->booleanNode('capture_soft_fails')->defaultTrue()->end()
                        ->booleanNode('isolate_context_by_message')->defaultTrue()->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @phpstan-param ArrayNodeDefinition<NodeParentInterface|null> $rootNode
     */
    private function addSchedulerSection(ArrayNodeDefinition $rootNode): void
    {
        // @phpstan-ignore-next-line
        $rootNode
            ->children()
                ->arrayNode('scheduler')
                    ->info('Sends cron check-ins for every recurring message of the Symfony Scheduler.')
                    ->canBeEnabled()
                    ->fixXmlConfig('excluded_message')
                    ->children()
                        ->arrayNode('excluded_messages')
                            ->info('Message classes, commands, service calls or monitor slugs that are not monitored. Values wrapped in slashes are regular expressions.')
                            ->scalarPrototype()
                                ->cannotBeEmpty()
                                ->validate()
                                    ->ifTrue(static function ($value): bool {
                                        return !\is_string($value);
                                    })
                                    ->thenInvalid('Expected a string, but got %s.')
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();
    }

    /**
     * @phpstan-param ArrayNodeDefinition<NodeParentInterface|null> $rootNode
     */
    private function addDistributedTracingSection(ArrayNodeDefinition $rootNode): void
    {
        // @phpstan-ignore-next-line
        $rootNode
            ->children()
                ->arrayNode('tracing')
                    ->canBeDisabled()
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('dbal')
                            ->{class_exists(DoctrineBundle::class) ? 'canBeDisabled' : 'canBeEnabled'}()
                            ->fixXmlConfig('connection')
                            ->children()
                                ->booleanNode('ignore_prepare_spans')->defaultFalse()->end()
                                ->arrayNode('connections')
                                    ->scalarPrototype()->end()
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('twig')
                            ->{class_exists(TwigBundle::class) ? 'canBeDisabled' : 'canBeEnabled'}()
                        ->end()
                        ->arrayNode('cache')
                            ->{class_exists(CacheItem::class) ? 'canBeDisabled' : 'canBeEnabled'}()
                        ->end()
                        ->arrayNode('http_client')
                            ->{class_exists(HttpClient::class) ? 'canBeDisabled' : 'canBeEnabled'}()
                        ->end()
                        ->arrayNode('messenger')
                            ->{interface_exists(MessageBusInterface::class) ? 'canBeDisabled' : 'canBeEnabled'}()
                        ->end()
                        ->arrayNode('console')
                            ->addDefaultsIfNotSet()
                            ->fixXmlConfig('excluded_command')
                            ->children()
                                ->arrayNode('excluded_commands')
                                    ->scalarPrototype()->end()
                                    ->defaultValue(['messenger:consume'])
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end();

        // Symfony 8.2+ resolves the `enabled` node of `canBeDisabled()` sections at compile time.
        // Keep resolving it at runtime, so the tracing listeners can read the env var when they run.
        $tracingEnabledNode = $rootNode->find('tracing.enabled');

        if (method_exists($tracingEnabledNode, 'resolvesAtCompileTime')) {
            $tracingEnabledNode->resolvesAtCompileTime(false);
        }
    }
}
