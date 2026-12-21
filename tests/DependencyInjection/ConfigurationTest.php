<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\DependencyInjection;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use PHPUnit\Framework\TestCase;
use Sentry\DataCollection\HttpMessageType;
use Sentry\Options;
use Sentry\SentryBundle\DependencyInjection\Configuration;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Messenger\MessageBusInterface;

final class ConfigurationTest extends TestCase
{
    public function testProcessConfigurationWithDefaultConfiguration(): void
    {
        $expectedBundleDefaultConfig = [
            'register_error_listener' => true,
            'register_error_handler' => true,
            'register_monolog_handler' => false,
            'options' => [
                'integrations' => [],
                'prefixes' => [],
                'log_flush_threshold' => null,
                'metric_flush_threshold' => null,
                'environment' => '%kernel.environment%',
                'release' => '%env(default::SENTRY_RELEASE)%',
                'ignore_exceptions' => [],
                'ignore_transactions' => [],
                'trace_ignore_status_codes' => (new Options())->getTraceIgnoreStatusCodes(),
                'tags' => [],
                'in_app_exclude' => [
                    '%kernel.cache_dir%',
                    '%kernel.project_dir%/vendor',
                    '%kernel.build_dir%',
                ],
                'in_app_include' => [],
                'class_serializers' => [],
            ],
            'messenger' => [
                'enabled' => interface_exists(MessageBusInterface::class),
                'capture_soft_fails' => true,
                'isolate_context_by_message' => true,
            ],
            'scheduler' => [
                'enabled' => false,
                'excluded_messages' => [],
            ],
            'tracing' => [
                'enabled' => true,
                'dbal' => [
                    'enabled' => class_exists(DoctrineBundle::class),
                    'ignore_prepare_spans' => false,
                    'connections' => [],
                ],
                'twig' => [
                    'enabled' => class_exists(TwigBundle::class),
                ],
                'cache' => [
                    'enabled' => class_exists(CacheItem::class),
                ],
                'http_client' => [
                    'enabled' => class_exists(HttpClient::class),
                ],
                'messenger' => [
                    'enabled' => interface_exists(MessageBusInterface::class),
                ],
                'console' => [
                    'excluded_commands' => ['messenger:consume'],
                ],
            ],
        ];

        if (Kernel::VERSION_ID < 50200) {
            array_pop($expectedBundleDefaultConfig['options']['in_app_exclude']);
            $this->assertNotContains('%kernel.build_dir%', $expectedBundleDefaultConfig['options']['in_app_exclude'], 'Precondition failed, wrong default removed');
        }

        $this->assertSame($expectedBundleDefaultConfig, $this->processConfiguration([]));
    }

    /**
     * @param int|float $value
     *
     * @dataProvider sampleRateOptionDataProvider
     */
    public function testSampleRateOption($value): void
    {
        $config = $this->processConfiguration(['options' => ['sample_rate' => $value]]);

        $this->assertIsArray($config['options']);
        $this->assertSame($value, $config['options']['sample_rate']);
    }

    /**
     * @return \Generator<mixed>
     */
    public function sampleRateOptionDataProvider(): \Generator
    {
        yield [0];
        yield [1];
        yield [0.0];
        yield [1.0];
        yield [0.01];
        yield [0.9];
    }

    /**
     * @param int|float $value
     *
     * @dataProvider sampleRateOptionWithInvalidValuesDataProvider
     */
    public function testSampleRateOptionWithInvalidValues($value, string $exceptionMessage): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($exceptionMessage);

        $this->processConfiguration(['options' => ['sample_rate' => $value]]);
    }

    /**
     * @return \Generator<mixed>
     */
    public function sampleRateOptionWithInvalidValuesDataProvider(): \Generator
    {
        yield [
            -1,
            'The value -1 is too small for path "sentry.options.sample_rate". Should be greater than or equal to 0',
        ];

        yield [
            2,
            'The value 2 is too big for path "sentry.options.sample_rate". Should be less than or equal to 1',
        ];

        yield [
            -0.1,
            'The value -0.1 is too small for path "sentry.options.sample_rate". Should be greater than or equal to 0',
        ];

        yield [
            1.01,
            'The value 1.01 is too big for path "sentry.options.sample_rate". Should be less than or equal to 1',
        ];
    }

    /**
     * @param int|float|null $value
     *
     * @dataProvider tracesSampleRateOptionDataProvider
     */
    public function testTracesSampleRateOption($value): void
    {
        $config = $this->processConfiguration(['options' => ['traces_sample_rate' => $value]]);

        $this->assertIsArray($config['options']);
        $this->assertSame($value, $config['options']['traces_sample_rate']);
    }

    /**
     * @return \Generator<mixed>
     */
    public function tracesSampleRateOptionDataProvider(): \Generator
    {
        yield [null];
        yield [0];
        yield [1];
        yield [0.0];
        yield [1.0];
        yield [0.01];
        yield [0.9];
    }

    /**
     * @param int|float $value
     *
     * @dataProvider tracesSampleRateOptionWithInvalidValuesDataProvider
     */
    public function testTracesSampleRateOptionWithInvalidValues($value, string $exceptionMessage): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($exceptionMessage);

        $this->processConfiguration(['options' => ['traces_sample_rate' => $value]]);
    }

    /**
     * @return \Generator<mixed>
     */
    public function tracesSampleRateOptionWithInvalidValuesDataProvider(): \Generator
    {
        yield [
            -1,
            'The value -1 is too small for path "sentry.options.traces_sample_rate". Should be greater than or equal to 0',
        ];

        yield [
            2,
            'The value 2 is too big for path "sentry.options.traces_sample_rate". Should be less than or equal to 1',
        ];

        yield [
            -0.1,
            'The value -0.1 is too small for path "sentry.options.traces_sample_rate". Should be greater than or equal to 0',
        ];

        yield [
            1.01,
            'The value 1.01 is too big for path "sentry.options.traces_sample_rate". Should be less than or equal to 1',
        ];
    }

    /**
     * @param int|float|null $value
     *
     * @dataProvider profilesSampleRateOptionDataProvider
     */
    public function testProfilesSampleRateOption($value): void
    {
        $config = $this->processConfiguration(['options' => ['profiles_sample_rate' => $value]]);

        $this->assertIsArray($config['options']);
        $this->assertSame($value, $config['options']['profiles_sample_rate']);
    }

    /**
     * @return \Generator<mixed>
     */
    public function profilesSampleRateOptionDataProvider(): \Generator
    {
        yield [null];
        yield [0];
        yield [1];
        yield [0.0];
        yield [1.0];
        yield [0.01];
        yield [0.9];
    }

    /**
     * @param int|float $value
     *
     * @dataProvider profilesSampleRateOptionWithInvalidValuesDataProvider
     */
    public function testProfilesSampleRateOptionWithInvalidValues($value, string $exceptionMessage): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($exceptionMessage);

        $this->processConfiguration(['options' => ['profiles_sample_rate' => $value]]);
    }

    /**
     * @return \Generator<mixed>
     */
    public function profilesSampleRateOptionWithInvalidValuesDataProvider(): \Generator
    {
        yield [
            -1,
            'The value -1 is too small for path "sentry.options.profiles_sample_rate". Should be greater than or equal to 0',
        ];

        yield [
            2,
            'The value 2 is too big for path "sentry.options.profiles_sample_rate". Should be less than or equal to 1',
        ];

        yield [
            -0.1,
            'The value -0.1 is too small for path "sentry.options.profiles_sample_rate". Should be greater than or equal to 0',
        ];

        yield [
            1.01,
            'The value 1.01 is too big for path "sentry.options.profiles_sample_rate". Should be less than or equal to 1',
        ];
    }

    public function testOrgIdOption(): void
    {
        /** @var array{options: array{org_id: int}} $config */
        $config = $this->processConfiguration(['options' => ['org_id' => 1]]);

        $this->assertSame(1, $config['options']['org_id']);
    }

    /**
     * @dataProvider invalidProfilingOptionsDataProvider
     *
     * @param mixed $value
     */
    public function testInvalidProfilingOptions(string $option, $value, string $exceptionMessage): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($exceptionMessage);

        $this->processConfiguration(['options' => [$option => $value]]);
    }

    /**
     * @return \Generator<mixed>
     */
    public static function invalidProfilingOptionsDataProvider(): \Generator
    {
        yield ['profile_lifecycle', 'request', 'The value "request" is not allowed for path "sentry.options.profile_lifecycle". Permissible values: "manual", "trace"'];
        yield ['profile_session_sample_rate', 2, 'The value 2 is too big for path "sentry.options.profile_session_sample_rate". Should be less than or equal to 1'];
    }

    /**
     * @dataProvider profilerFactoryOptionDataProvider
     */
    public function testProfilerFactoryOption(?string $value): void
    {
        /** @var array{options: array{profiler_factory: string|null}} $config */
        $config = $this->processConfiguration(['options' => ['profiler_factory' => $value]]);

        $this->assertSame($value, $config['options']['profiler_factory']);
    }

    /**
     * @return \Generator<mixed>
     */
    public static function profilerFactoryOptionDataProvider(): \Generator
    {
        yield ['App\\Sentry\\Profiling\\ProfilerFactory'];
        yield [null];
    }

    /**
     * @dataProvider httpEnableCurlShareHandleOptionDataProvider
     */
    public function testHttpEnableCurlShareHandleOption(bool $value): void
    {
        /** @var array{options: array{http_enable_curl_share_handle: bool}} $config */
        $config = $this->processConfiguration(['options' => ['http_enable_curl_share_handle' => $value]]);

        $this->assertSame($value, $config['options']['http_enable_curl_share_handle']);
    }

    /**
     * @return \Generator<mixed>
     */
    public static function httpEnableCurlShareHandleOptionDataProvider(): \Generator
    {
        yield [true];
        yield [false];
    }

    public function testLogFlushThresholdOption(): void
    {
        /** @var array{options: array{log_flush_threshold: int}} $config */
        $config = $this->processConfiguration(['options' => ['log_flush_threshold' => 2]]);

        $this->assertSame(2, $config['options']['log_flush_threshold']);
    }

    public function testLogFlushThresholdOptionCanBeNull(): void
    {
        /** @var array{options: array{log_flush_threshold: null}} $config */
        $config = $this->processConfiguration(['options' => ['log_flush_threshold' => null]]);

        $this->assertNull($config['options']['log_flush_threshold']);
    }

    public function testMaxValueLengthCanBeResetToNull(): void
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [
            ['options' => ['max_value_length' => 255]],
            ['options' => ['max_value_length' => null]],
        ]);

        $this->assertIsArray($config['options']);
        $this->assertNull($config['options']['max_value_length']);
    }

    /**
     * @param mixed   $value
     * @param mixed[] $expected
     *
     * @dataProvider traceIgnoreStatusCodesOptionDataProvider
     */
    public function testTraceIgnoreStatusCodesOption($value, array $expected): void
    {
        /** @var array{options: array{trace_ignore_status_codes: mixed[]}} $config */
        $config = $this->processConfiguration(['options' => ['trace_ignore_status_codes' => $value]]);

        $this->assertSame($expected, $config['options']['trace_ignore_status_codes']);
    }

    public function traceIgnoreStatusCodesOptionDataProvider(): \Generator
    {
        yield 'single status code' => [[404], [404]];
        yield 'multiple status codes' => [[404, 403], [404, 403]];
        yield 'status code range' => [[[500, 599]], [[500, 599]]];
        yield 'status codes and range' => [[404, [500, 599]], [404, [500, 599]]];
        yield 'single value is cast to a list' => [404, [404]];
        yield 'string values as passed from XML config' => [['404', '403'], [404, 403]];
        yield 'empty list overrides the default' => [[], []];
    }

    /**
     * @param mixed $value
     *
     * @dataProvider traceIgnoreStatusCodesOptionWithInvalidValuesDataProvider
     */
    public function testTraceIgnoreStatusCodesOptionWithInvalidValues($value): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "sentry.options.trace_ignore_status_codes": each entry must be a status code (e.g. 404) or an inclusive range (e.g. [500, 599]).');

        $this->processConfiguration(['options' => ['trace_ignore_status_codes' => $value]]);
    }

    public function traceIgnoreStatusCodesOptionWithInvalidValuesDataProvider(): \Generator
    {
        yield 'string' => [['not-a-status-code']];
        yield 'range as string' => [['500-599']];
        yield 'float' => [[404.5]];
        yield 'range with a single value' => [[[500]]];
        yield 'range with too many values' => [[[500, 502, 599]]];
        yield 'descending range' => [[[599, 500]]];
        yield 'range of strings' => [[['500', '599']]];
    }

    /**
     * @param mixed $value
     *
     * @dataProvider schedulerExcludedMessagesWithInvalidValuesDataProvider
     */
    public function testSchedulerExcludedMessagesWithInvalidValues($value): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processConfiguration(['scheduler' => ['excluded_messages' => [$value]]]);
    }

    public function schedulerExcludedMessagesWithInvalidValuesDataProvider(): \Generator
    {
        yield 'empty string' => [''];
        yield 'null' => [null];
        yield 'integer' => [1];
        yield 'boolean' => [true];
    }

    /**
     * @dataProvider strictTraceContinuationOptionDataProvider
     */
    public function testStrictTraceContinuationOption(bool $value): void
    {
        /** @var array{options: array{strict_trace_continuation: bool}} $config */
        $config = $this->processConfiguration(['options' => ['strict_trace_continuation' => $value]]);

        $this->assertSame($value, $config['options']['strict_trace_continuation']);
    }

    public function strictTraceContinuationOptionDataProvider(): \Generator
    {
        yield [true];
        yield [false];
    }

    /**
     * @param bool|string $value
     *
     * @dataProvider spotlightOptionDataProvider
     */
    public function testSpotlightOption($value): void
    {
        /** @var array{options: array{spotlight: bool|string}} $config */
        $config = $this->processConfiguration(['options' => ['spotlight' => $value]]);

        $this->assertSame($value, $config['options']['spotlight']);
    }

    public function spotlightOptionDataProvider(): \Generator
    {
        yield [true];
        yield [false];
        yield ['http://localhost:8969'];
    }

    public function testSpotlightOptionWithInvalidValue(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Invalid configuration for path "sentry.options.spotlight": the value must be a boolean or the URL of the Spotlight sidecar.');

        $this->processConfiguration(['options' => ['spotlight' => 1]]);
    }

    /**
     * @dataProvider ignorePrepareSpansOptionDataProvider
     */
    public function testIgnorePrepareSpansOption(bool $value): void
    {
        /** @var array{tracing: array{dbal: array{ignore_prepare_spans: bool}}} $config */
        $config = $this->processConfiguration(['tracing' => ['dbal' => ['ignore_prepare_spans' => $value]]]);

        $this->assertSame($value, $config['tracing']['dbal']['ignore_prepare_spans']);
    }

    public function ignorePrepareSpansOptionDataProvider(): \Generator
    {
        yield [true];
        yield [false];
    }

    public function testDataCollectionOptionIsNotSetWhenNull(): void
    {
        /** @var array{options: array<string, mixed>} $config */
        $config = $this->processConfiguration(['options' => ['data_collection' => null]]);

        $this->assertArrayNotHasKey('data_collection', $config['options']);
    }

    public function testDataCollectionOptionIsUnsetWhenNullOverridesAnEarlierConfig(): void
    {
        $processor = new Processor();
        /** @var array{options: array<string, mixed>} $config */
        $config = $processor->processConfiguration(new Configuration(), [
            ['options' => ['data_collection' => ['user_info' => true]]],
            ['options' => ['data_collection' => null]],
        ]);

        $this->assertArrayNotHasKey('data_collection', $config['options']);
    }

    public function testDataCollectionOptionOverridesAnEarlierNullConfig(): void
    {
        $processor = new Processor();
        /** @var array{options: array{data_collection: array<string, mixed>}} $config */
        $config = $processor->processConfiguration(new Configuration(), [
            ['options' => ['data_collection' => null]],
            ['options' => ['data_collection' => ['user_info' => true]]],
        ]);

        $this->assertSame(['user_info' => true, 'http_bodies' => HttpMessageType::TYPES], $config['options']['data_collection']);
    }

    public function testDataCollectionOptionDoesNotAcceptFalse(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid configuration for path "sentry.options.data_collection": the value false is not supported, use null to apply the defaults.');

        $this->processConfiguration(['options' => ['data_collection' => false]]);
    }

    public function testDataCollectionOptionWithEmptyArrayUsesDefaults(): void
    {
        /** @var array{options: array{data_collection: array<string, mixed>}} $config */
        $config = $this->processConfiguration(['options' => ['data_collection' => []]]);

        $this->assertSame(['http_bodies' => HttpMessageType::TYPES], $config['options']['data_collection']);
    }

    public function testDataCollectionHttpHeadersWithoutValueAreExpanded(): void
    {
        /** @var array{options: array{data_collection: array<string, mixed>}} $config */
        $config = $this->processConfiguration(['options' => ['data_collection' => ['http_headers' => null]]]);

        $this->assertSame([
            'request' => ['terms' => []],
            'response' => ['terms' => []],
        ], $config['options']['data_collection']['http_headers']);
    }

    /**
     * @testWith [true, "denyList"]
     *           [false, "off"]
     */
    public function testDataCollectionStackFrameVariablesAcceptBooleans(bool $value, string $expectedMode): void
    {
        /** @var array{options: array{data_collection: array<string, mixed>}} $config */
        $config = $this->processConfiguration(['options' => ['data_collection' => ['stack_frame_variables' => $value]]]);

        $this->assertSame(['mode' => $expectedMode, 'terms' => []], $config['options']['data_collection']['stack_frame_variables']);
    }

    public function testDataCollectionListsAreReplacedWhenMerged(): void
    {
        $processor = new Processor();
        /** @var array{options: array{data_collection: array<string, mixed>}} $config */
        $config = $processor->processConfiguration(new Configuration(), [
            ['options' => ['data_collection' => [
                'cookies' => ['mode' => 'allowList', 'terms' => ['theme']],
                'http_bodies' => ['incomingRequest'],
            ]]],
            ['options' => ['data_collection' => [
                'cookies' => ['terms' => ['locale']],
                'http_bodies' => [],
            ]]],
        ]);

        $this->assertSame([
            'cookies' => ['mode' => 'allowList', 'terms' => ['locale']],
            'http_bodies' => [],
        ], $config['options']['data_collection']);
    }

    /**
     * @param array<string, mixed> $dataCollection
     *
     * @dataProvider dataCollectionOptionWithInvalidValuesDataProvider
     */
    public function testDataCollectionOptionWithInvalidValues(array $dataCollection, string $exceptionMessage): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($exceptionMessage);

        $this->processConfiguration(['options' => ['data_collection' => $dataCollection]]);
    }

    public function dataCollectionOptionWithInvalidValuesDataProvider(): \Generator
    {
        yield [
            ['cookies' => ['mode' => 'invalid']],
            'The value "invalid" is not allowed for path "sentry.options.data_collection.cookies.mode".',
        ];

        yield [
            ['url_query_params' => ['terms' => [1]]],
            'Invalid configuration for path "sentry.options.data_collection.url_query_params.terms.0": Expected a string, but got 1.',
        ];

        yield [
            ['http_headers' => ['mode' => 'off', 'request' => ['mode' => 'denyList']]],
            'Unrecognized option "mode" under "sentry.options.data_collection.http_headers".',
        ];

        yield [
            ['http_bodies' => ['invalid']],
            'The value "invalid" is not allowed for path "sentry.options.data_collection.http_bodies.0".',
        ];

        yield [
            ['frame_context_lines' => -1],
            'The value -1 is too small for path "sentry.options.data_collection.frame_context_lines". Should be greater than or equal to 0',
        ];
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function processConfiguration(array $values): array
    {
        $processor = new Processor();

        return $processor->processConfiguration(new Configuration(), ['sentry' => $values]);
    }

    /**
     * @dataProvider maxRequestBodySizeValuesDataProvider
     */
    public function testMaxRequestBodySizeValues(string $maxRequestBodySize): void
    {
        $options = new Options();
        $options->setMaxRequestBodySize($maxRequestBodySize);
        $this->assertSame($maxRequestBodySize, $options->getMaxRequestBodySize());
    }

    public function maxRequestBodySizeValuesDataProvider(): \Generator
    {
        yield ['never'];
        yield ['small'];
        yield ['medium'];
        yield ['always'];
    }

    public function testMaxRequestBodySizeOptionDoesNotAcceptNone(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('The value "none" is not allowed for path "sentry.options.max_request_body_size".');

        $this->processConfiguration(['options' => ['max_request_body_size' => 'none']]);
    }

    /**
     * @param mixed $value
     *
     * @dataProvider optionsRemovedFromTheSdkDataProvider
     */
    public function testOptionsRemovedFromTheSdkAreRejected(string $option, $value): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage(\sprintf('Unrecognized option "%s" under "sentry.options"', $option));

        $this->processConfiguration(['options' => [$option => $value]]);
    }

    public function optionsRemovedFromTheSdkDataProvider(): \Generator
    {
        yield ['enable_tracing', true];
        yield ['attach_metric_code_locations', true];
        yield ['spotlight_url', 'http://localhost:8969'];
        yield ['before_send_metrics', 'App\\Sentry\\BeforeSendMetricsCallback'];
    }

    public function testTopLevelLoggerOptionIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Unrecognized option "logger" under "sentry"');

        $this->processConfiguration(['logger' => 'app.logger']);
    }
}
