<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\DependencyInjection\Compiler;

use PHPUnit\Framework\TestCase;
use Sentry\SentryBundle\DependencyInjection\Compiler\CacheTracingPass;
use Sentry\SentryBundle\Sentry;
use Sentry\SentryBundle\Tracing\Cache\TraceableCacheAdapter;
use Sentry\SentryBundle\Tracing\Cache\TraceableCacheAdapterForV3WithNamespace;
use Sentry\SentryBundle\Tracing\Cache\TraceableTagAwareCacheAdapter;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\ChainAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\PhpArrayAdapter;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\Cache\DataCollector\CacheDataCollector;
use Symfony\Component\Cache\DependencyInjection\CacheCollectorPass;
use Symfony\Component\Cache\DependencyInjection\CachePoolPass;
use Symfony\Component\Cache\DependencyInjection\CachePoolPrunerPass;
use Symfony\Component\Cache\Messenger\EarlyExpirationDispatcher;
use Symfony\Component\Cache\Messenger\EarlyExpirationHandler;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\Compiler\RegisterReverseContainerPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\ReverseContainer;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Cache\NamespacedPoolInterface;

final class CacheTracingPassTest extends TestCase
{
    /**
     * @dataProvider processDataProvider
     *
     * @param array<string, Definition> $definitions
     */
    public function testProcess(array $definitions, string $expectedDefinitionClass, string $expectedInnerDefinitionClass): void
    {
        $container = $this->createContainerBuilder(true);
        $container->addDefinitions($definitions);
        $container->compile();

        $cacheTraceableDefinition = $container->findDefinition('app.cache');

        $this->assertSame($expectedDefinitionClass, $cacheTraceableDefinition->getClass());
        $this->assertInstanceOf(Definition::class, $cacheTraceableDefinition->getArgument(1));
        $this->assertSame($expectedInnerDefinitionClass, $cacheTraceableDefinition->getArgument(1)->getClass());

        if (interface_exists(NamespacedPoolInterface::class)) {
            $this->assertNotInstanceOf(NamespacedPoolInterface::class, $container->get('app.cache'));
        }
    }

    public function testPhpArrayAdapterKeepsItsKeyPrefixFallback(): void
    {
        if (!interface_exists(NamespacedPoolInterface::class) || !class_exists(PhpArrayAdapter::class) || is_subclass_of(PhpArrayAdapter::class, NamespacedPoolInterface::class)) {
            $this->markTestSkipped('This test requires a PhpArrayAdapter without namespace support.');
        }

        $container = $this->createContainerBuilder(true);
        $container->register('app.cache', PhpArrayAdapter::class)
            ->setArguments([__DIR__ . '/missing-cache.php', new Definition(ArrayAdapter::class)])
            ->setPublic(true)
            ->addTag('cache.pool');
        $container->compile();

        $pool = $container->get('app.cache');
        $this->assertInstanceOf(TraceableCacheAdapter::class, $pool);
        $this->assertNotInstanceOf(NamespacedPoolInterface::class, $pool);

        $proxy = new ProxyAdapter($pool, 'blue.');
        $proxy->save($proxy->getItem('key')->set('sample'));
        $this->assertSame('sample', $proxy->getItem('key')->get());
        $this->assertFalse($pool->hasItem('key'));
        $this->assertTrue($pool->hasItem('blue.key'));
    }

    public function testNamespaceSupportFollowsThePoolReturnedByTheFactory(): void
    {
        if (!method_exists(ArrayAdapter::class, 'withSubNamespace') || !method_exists(TagAwareAdapter::class, 'withSubNamespace')) {
            $this->markTestSkipped('This test requires cache adapters with namespace support.');
        }

        $plainAdapter = $this->createMock(AdapterInterface::class);
        $plainTagAwareAdapter = $this->createMock(TagAwareAdapterInterface::class);

        $container = $this->createContainerBuilder(true);
        $container->register('app.cache', AdapterInterface::class)
            ->setFactory([self::class, 'createArrayAdapter'])
            ->setPublic(true)
            ->addTag('cache.pool');
        $container->register('app.tags', TagAwareAdapterInterface::class)
            ->setFactory([self::class, 'createTagAwareAdapter'])
            ->setPublic(true)
            ->addTag('cache.pool');
        $container->register('app.plain_cache.factory', \Closure::class)
            ->setSynthetic(true);
        $container->register('app.plain_tags.factory', \Closure::class)
            ->setSynthetic(true);
        $container->register('app.plain_cache', AdapterInterface::class)
            ->setFactory([new Reference('app.plain_cache.factory'), '__invoke'])
            ->setPublic(true)
            ->addTag('cache.pool');
        $container->register('app.plain_tags', TagAwareAdapterInterface::class)
            ->setFactory([new Reference('app.plain_tags.factory'), '__invoke'])
            ->setPublic(true)
            ->addTag('cache.pool');
        $container->compile();

        $container->set('app.plain_cache.factory', static function () use ($plainAdapter): AdapterInterface {
            return $plainAdapter;
        });
        $container->set('app.plain_tags.factory', static function () use ($plainTagAwareAdapter): TagAwareAdapterInterface {
            return $plainTagAwareAdapter;
        });

        foreach (['app.cache' => TraceableCacheAdapter::class, 'app.tags' => TraceableTagAwareCacheAdapter::class] as $id => $class) {
            $pool = $container->get($id);
            $this->assertInstanceOf($class, $pool);
            $this->assertInstanceOf(NamespacedPoolInterface::class, $pool);
            $blue = $pool->withSubNamespace('blue');
            $this->assertInstanceOf($class, $blue);
            $blue->save($blue->getItem('key')->set('sample'));
            $this->assertSame('sample', $blue->getItem('key')->get());
            $this->assertFalse($pool->hasItem('key'));
        }

        foreach (['app.plain_cache' => TraceableCacheAdapter::class, 'app.plain_tags' => TraceableTagAwareCacheAdapter::class] as $id => $class) {
            $pool = $container->get($id);
            $this->assertInstanceOf($class, $pool);
            $this->assertNotInstanceOf(NamespacedPoolInterface::class, $pool);
        }
    }

    public function testLazyFactoryPoolAndNamespacedInterfaceDeclaredPool(): void
    {
        if (!interface_exists(NamespacedPoolInterface::class)) {
            $this->markTestSkipped('Namespaced caches are not supported by this Symfony version.');
        }

        $container = $this->createContainerBuilder(true);
        $container->register('app.lazy_factory', AdapterInterface::class)
            ->setFactory([self::class, 'createArrayAdapter'])
            ->setLazy(true)
            ->setPublic(true)
            ->addTag('cache.pool');
        $container->register('app.lazy_namespaced', NamespacedPoolInterface::class)
            ->setFactory([self::class, 'createArrayAdapter'])
            ->setLazy(true)
            ->setPublic(true)
            ->addTag('cache.pool');
        $container->compile();

        $lazyFactory = $container->findDefinition('app.lazy_factory');
        $this->assertSame(TraceableCacheAdapter::class, $lazyFactory->getClass());
        $this->assertNull($lazyFactory->getFactory());

        $lazyNamespaced = $container->findDefinition('app.lazy_namespaced');
        $this->assertSame(TraceableCacheAdapterForV3WithNamespace::class, $lazyNamespaced->getClass());
        $this->assertNull($lazyNamespaced->getFactory());
    }

    public static function createArrayAdapter(): AdapterInterface
    {
        return new ArrayAdapter();
    }

    public static function createTagAwareAdapter(): TagAwareAdapterInterface
    {
        return new TagAwareAdapter(new ArrayAdapter());
    }

    /**
     * @return \Generator<mixed>
     */
    public function processDataProvider(): \Generator
    {
        $cacheAdapter = $this->createMock(AdapterInterface::class);
        $tagAwareCacheAdapter = $this->createMock(TagAwareAdapterInterface::class);

        yield 'Cache pool adapter service' => [
            [
                'app.cache' => (new Definition(\get_class($cacheAdapter)))
                    ->setPublic(true)
                    ->addTag('cache.pool'),
            ],
            TraceableCacheAdapter::class,
            \get_class($cacheAdapter),
        ];

        yield 'Tag-aware cache adapter service' => [
            [
                'app.cache' => (new Definition(\get_class($tagAwareCacheAdapter)))
                    ->setPublic(true)
                    ->addTag('cache.pool'),
            ],
            TraceableTagAwareCacheAdapter::class,
            \get_class($tagAwareCacheAdapter),
        ];

        yield 'Cache pool adapter service inheriting parent service' => [
            [
                'app.cache.parent' => new Definition(\get_class($cacheAdapter)),
                'app.cache' => (new ChildDefinition('app.cache.parent'))
                    ->setPublic(true)
                    ->addTag('cache.pool'),
            ],
            TraceableCacheAdapter::class,
            \get_class($cacheAdapter),
        ];

        yield 'Tag-aware cache pool adapter service inheriting parent service and overriding class' => [
            [
                'app.cache.parent' => new Definition(\get_class($cacheAdapter)),
                'app.cache' => (new ChildDefinition('app.cache.parent'))
                    ->setClass(\get_class($tagAwareCacheAdapter))
                    ->setPublic(true)
                    ->addTag('cache.pool'),
            ],
            TraceableTagAwareCacheAdapter::class,
            \get_class($tagAwareCacheAdapter),
        ];

        yield 'Tag-aware cache pool adapter service inheriting multiple parent services' => [
            [
                'app.cache.parent_1' => new Definition(\get_class($cacheAdapter)),
                'app.cache.parent_2' => (new ChildDefinition('app.cache.parent_1'))
                    ->setClass(\get_class($tagAwareCacheAdapter)),
                'app.cache' => (new ChildDefinition('app.cache.parent_2'))
                    ->setPublic(true)
                    ->addTag('cache.pool'),
            ],
            TraceableTagAwareCacheAdapter::class,
            \get_class($tagAwareCacheAdapter),
        ];

        yield 'Tag-aware cache pool adapter service inheriting parent service' => [
            [
                'app.cache.parent' => new Definition(\get_class($tagAwareCacheAdapter)),
                'app.cache' => (new ChildDefinition('app.cache.parent'))
                    ->setPublic(true)
                    ->addTag('cache.pool'),
            ],
            TraceableTagAwareCacheAdapter::class,
            \get_class($tagAwareCacheAdapter),
        ];
    }

    public function testProcessDoesNothingIfCachePoolServiceDefinitionIsAbstract(): void
    {
        $cacheAdapter = $this->createMock(AdapterInterface::class);
        $container = $this->createContainerBuilder(true);

        $container->register('app.cache', \get_class($cacheAdapter))
            ->setPublic(true)
            ->setAbstract(true)
            ->addTag('cache.pool');

        $container->compile();

        $this->assertFalse($container->hasDefinition('app.cache'));
    }

    public function testProcessDoesNothingIfConditionsForEnablingTracingAreMissing(): void
    {
        $container = $this->createContainerBuilder(false);
        $container->register('app.cache', AdapterInterface::class);
        $container->compile();

        $this->assertFalse($container->hasDefinition('app.cache.traceable.inner'));
    }

    public function testProcessPreservesEarlyExpirationAndCustomTags(): void
    {
        if (!class_exists(EarlyExpirationDispatcher::class) || !interface_exists(MessageBusInterface::class) || !class_exists(ReverseContainer::class)) {
            $this->markTestSkipped('This test requires Symfony Cache with Messenger support.');
        }

        $container = $this->createEarlyExpirationContainerBuilder();
        $container->register('console.command.cache_pool_prune', \stdClass::class)
            ->setPublic(true)
            ->setArguments([[]]);
        $container->setDefinition('cache.catalog', (new ChildDefinition('cache.adapter.filesystem'))
            ->setPublic(true)
            ->setShared(false)
            ->setLazy(true)
            ->addTag('app.custom_cache')
            ->addTag('cache.pool', ['early_expiration_message_bus' => 'messenger.default_bus']));

        $container->compile();

        $outer = $container->findDefinition('cache.catalog');
        $this->assertSame($this->expectedWrapperClass(FilesystemAdapter::class), $outer->getClass());
        $this->assertTrue($outer->isPublic());
        $this->assertFalse($outer->isShared());
        $this->assertTrue($outer->isLazy());
        $this->assertTrue($outer->hasTag('app.custom_cache'));
        $this->assertFalse($outer->hasTag('container.reversible'));
        $this->assertSame([['setEarlyExpiration', [true]]], $outer->getMethodCalls());

        $innerRef = $outer->getArgument(1);
        $this->assertInstanceOf(Reference::class, $innerRef);
        $this->assertSame('cache.catalog.traceable.inner', (string) $innerRef);

        $inner = $container->findDefinition('cache.catalog.traceable.inner');
        $this->assertSame(FilesystemAdapter::class, $inner->getClass());
        $this->assertFalse($inner->isPublic());
        $this->assertTrue($inner->hasTag('container.reversible'));
        $this->assertTrue($inner->hasTag('container.do_not_inline'));
        $this->assertSame('cache.catalog', $inner->getTag('cache.pool')[0]['name']);
        $this->assertSame('cache.catalog.traceable.inner', $this->getEarlyExpirationFactoryTarget($inner));

        $reverseLocator = $container->getDefinition('reverse_container')->getArgument(1);
        $this->assertInstanceOf(Definition::class, $reverseLocator);
        $locatorServices = $reverseLocator->getArgument(0);
        $this->assertIsArray($locatorServices);
        $this->assertArrayHasKey('cache.catalog.traceable.inner', $locatorServices);
        $this->assertArrayNotHasKey('cache.catalog', $locatorServices);

        $prunerArg = $container->getDefinition('console.command.cache_pool_prune')->getArgument(0);
        $this->assertInstanceOf(IteratorArgument::class, $prunerArg);
        $prunerTargets = array_map(static function (Reference $reference): string {
            return (string) $reference;
        }, $prunerArg->getValues());
        $this->assertContains('cache.catalog.traceable.inner', $prunerTargets);
    }

    public function testProcessPreservesInheritedAndChainedEarlyExpirationPools(): void
    {
        if (!class_exists(EarlyExpirationDispatcher::class) || !interface_exists(MessageBusInterface::class) || !class_exists(ReverseContainer::class)) {
            $this->markTestSkipped('This test requires Symfony Cache with Messenger support.');
        }

        $container = $this->createEarlyExpirationContainerBuilder();
        $container->setDefinition('cache.abstract_parent', (new ChildDefinition('cache.adapter.filesystem'))
            ->setAbstract(true)
            ->addTag('cache.pool', ['early_expiration_message_bus' => 'messenger.default_bus']));
        $container->setDefinition('cache.from_abstract', (new ChildDefinition('cache.abstract_parent'))
            ->setPublic(true)
            ->addTag('cache.pool'));
        $container->setDefinition('cache.parent', (new ChildDefinition('cache.adapter.filesystem'))
            ->setPublic(true)
            ->addTag('cache.pool', ['early_expiration_message_bus' => 'messenger.default_bus']));
        $container->setDefinition('cache.child', (new ChildDefinition('cache.parent'))
            ->setPublic(true)
            ->addTag('cache.pool'));
        $container->setDefinition('cache.chain', (new Definition(ChainAdapter::class, [['cache.adapter.array', 'cache.parent'], 0]))
            ->setPublic(true)
            ->addTag('cache.pool'));

        $container->compile();

        foreach (['cache.from_abstract', 'cache.parent', 'cache.child'] as $poolId) {
            $outer = $container->findDefinition($poolId);
            $this->assertSame($this->expectedWrapperClass(FilesystemAdapter::class), $outer->getClass(), $poolId);
            $this->assertSame([['setEarlyExpiration', [true]]], $outer->getMethodCalls(), $poolId);
            $this->assertInstanceOf(Reference::class, $outer->getArgument(1), $poolId);
            $this->assertSame($poolId . '.traceable.inner', (string) $outer->getArgument(1), $poolId);

            $inner = $container->findDefinition($poolId . '.traceable.inner');
            $this->assertSame(FilesystemAdapter::class, $inner->getClass(), $poolId);
            $this->assertTrue($inner->hasTag('container.reversible'), $poolId);
            $this->assertSame($poolId . '.traceable.inner', $this->getEarlyExpirationFactoryTarget($inner), $poolId);
        }

        $chainOuter = $container->findDefinition('cache.chain');
        $this->assertSame($this->expectedWrapperClass(ChainAdapter::class), $chainOuter->getClass());
        $this->assertSame([['setEarlyExpiration', [false]]], $chainOuter->getMethodCalls());
        $chainInner = $chainOuter->getArgument(1);
        $this->assertInstanceOf(Definition::class, $chainInner);
        $this->assertSame(ChainAdapter::class, $chainInner->getClass());
        $chainedAdapters = $chainInner->getArgument(0);
        $this->assertIsArray($chainedAdapters);
        $this->assertCount(2, $chainedAdapters);
        $this->assertInstanceOf(Definition::class, $chainedAdapters[0]);
        $this->assertInstanceOf(Definition::class, $chainedAdapters[1]);
        $this->assertSame(ArrayAdapter::class, $chainedAdapters[0]->getClass());
        $this->assertSame(FilesystemAdapter::class, $chainedAdapters[1]->getClass());
    }

    public function testProcessWorksWithCacheCollectorPassOnEarlyExpirationPool(): void
    {
        if (!class_exists(EarlyExpirationDispatcher::class) || !interface_exists(MessageBusInterface::class) || !class_exists(ReverseContainer::class)) {
            $this->markTestSkipped('This test requires Symfony Cache with Messenger support.');
        }

        $container = $this->createEarlyExpirationContainerBuilder(true);
        $container->setDefinition('cache.catalog', (new ChildDefinition('cache.adapter.filesystem'))
            ->setPublic(true)
            ->addTag('cache.pool', ['early_expiration_message_bus' => 'messenger.default_bus']));

        $container->compile();

        $outer = $container->findDefinition('cache.catalog');
        $this->assertSame($this->expectedWrapperClass(FilesystemAdapter::class), $outer->getClass());
        $this->assertInstanceOf(Reference::class, $outer->getArgument(1));
        $this->assertSame('cache.catalog.traceable.inner', (string) $outer->getArgument(1));

        $inner = $container->findDefinition('cache.catalog.traceable.inner');
        $this->assertSame(TraceableAdapter::class, $inner->getClass());
        $this->assertTrue($inner->hasTag('container.reversible'));

        $collectorCalls = $container->findDefinition('test.data_collector.cache')->getMethodCalls();
        $this->assertCount(1, $collectorCalls);
        $this->assertSame('addInstance', $collectorCalls[0][0]);
        $this->assertSame('cache.catalog', $collectorCalls[0][1][0]);
        $this->assertSame('cache.catalog.traceable.inner', (string) $collectorCalls[0][1][1]);
    }

    /**
     * @dataProvider unrecognizedEarlyExpirationWiringDataProvider
     */
    public function testProcessSkipsInstrumentationWhenEarlyExpirationWiringIsUnrecognized(Definition $poolDefinition): void
    {
        $container = $this->createContainerBuilder(true);
        $container->register('messenger.default_bus', \stdClass::class)->setPublic(true);
        $container->register('reverse_container', \stdClass::class)->setPublic(true);
        $container->setDefinition('cache.catalog', $poolDefinition);
        $container->compile();

        $compiled = $container->findDefinition('cache.catalog');
        $this->assertSame(FilesystemAdapter::class, $compiled->getClass());
        $this->assertFalse($container->hasDefinition('cache.catalog.traceable.inner'));
    }

    /**
     * @return \Generator<string, array{0: Definition}>
     */
    public static function unrecognizedEarlyExpirationWiringDataProvider(): \Generator
    {
        yield 'early_expiration_message_bus tag without setCallbackWrapper' => [
            (new Definition(FilesystemAdapter::class, ['', 0, sys_get_temp_dir()]))
                ->setPublic(true)
                ->addTag('cache.pool', ['early_expiration_message_bus' => 'messenger.default_bus'])
                ->addTag('container.reversible'),
        ];

        yield 'EarlyExpirationDispatcher without container.reversible tag' => [
            (new Definition(FilesystemAdapter::class, ['', 0, sys_get_temp_dir()]))
                ->setPublic(true)
                ->addTag('cache.pool')
                ->addMethodCall('setCallbackWrapper', [
                    (new Definition(EarlyExpirationDispatcher::class))
                        ->setArguments([
                            new Reference('messenger.default_bus'),
                            new Reference('reverse_container'),
                            (new Definition('callable'))->setFactory([new Reference('cache.catalog'), 'setCallbackWrapper'])->addArgument(null),
                        ]),
                ]),
        ];

        yield 'Unrecognized callback wrapper class' => [
            (new Definition(FilesystemAdapter::class, ['', 0, sys_get_temp_dir()]))
                ->setPublic(true)
                ->addTag('cache.pool')
                ->addTag('container.reversible')
                ->addMethodCall('setCallbackWrapper', [new Definition(\stdClass::class)]),
        ];

        yield 'EarlyExpirationDispatcher with unrecognized factory shape' => [
            (new Definition(FilesystemAdapter::class, ['', 0, sys_get_temp_dir()]))
                ->setPublic(true)
                ->addTag('cache.pool')
                ->addTag('container.reversible')
                ->addMethodCall('setCallbackWrapper', [
                    (new Definition(EarlyExpirationDispatcher::class))
                        ->setArguments([
                            new Reference('messenger.default_bus'),
                            new Reference('reverse_container'),
                            null,
                        ]),
                ]),
        ];
    }

    public function testProcessRewritesEarlyExpirationNamedArgumentFactory(): void
    {
        if (!class_exists(EarlyExpirationDispatcher::class)) {
            $this->markTestSkipped('This test requires Symfony Cache with EarlyExpirationDispatcher.');
        }

        $container = $this->createContainerBuilder(true);
        $container->register('messenger.default_bus', MessageBus::class)->setPublic(true);
        $container->register('reverse_container', \stdClass::class)->setPublic(true);
        $container->setDefinition('cache.catalog', (new Definition(FilesystemAdapter::class, ['', 0, sys_get_temp_dir()]))
            ->setPublic(true)
            ->addTag('cache.pool')
            ->addTag('container.reversible')
            ->addMethodCall('setCallbackWrapper', [
                (new Definition(EarlyExpirationDispatcher::class))
                    ->setArguments([
                        '$bus' => new Reference('messenger.default_bus'),
                        '$reverseContainer' => new Reference('reverse_container'),
                        '$callbackWrapper' => (new Definition('callable'))
                            ->setFactory([new Reference('cache.catalog'), 'setCallbackWrapper'])
                            ->addArgument(null),
                    ]),
            ]));

        $container->compile();

        $outer = $container->findDefinition('cache.catalog');
        $this->assertSame($this->expectedWrapperClass(FilesystemAdapter::class), $outer->getClass());
        $this->assertSame([['setEarlyExpiration', [true]]], $outer->getMethodCalls());

        $inner = $container->findDefinition('cache.catalog.traceable.inner');
        $this->assertSame('cache.catalog.traceable.inner', $this->getEarlyExpirationFactoryTarget($inner));
    }

    private function expectedWrapperClass(string $adapterClass): string
    {
        return is_a($adapterClass, NamespacedPoolInterface::class, true)
            ? TraceableCacheAdapterForV3WithNamespace::class
            : TraceableCacheAdapter::class;
    }

    private function createEarlyExpirationContainerBuilder(bool $withCollector = false): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('sentry.tracing.cache.enabled', true);
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.container_class', 'TestContainer');

        $container->register(Sentry::class, Sentry::class);
        $container->register('sentry.tracing.traceable_cache_adapter', TraceableCacheAdapter::class)
            ->setAbstract(true)
            ->setArgument(0, new Reference(Sentry::class))
            ->setArgument(1, null);
        $container->register('sentry.tracing.traceable_tag_aware_cache_adapter', TraceableTagAwareCacheAdapter::class)
            ->setAbstract(true)
            ->setArgument(0, new Reference(Sentry::class))
            ->setArgument(1, null);
        $container->register('cache.adapter.filesystem', FilesystemAdapter::class)
            ->setAbstract(true)
            ->setArguments(['', 0, sys_get_temp_dir()]);
        $container->register('cache.adapter.array', ArrayAdapter::class)
            ->setAbstract(true);
        $container->register('messenger.default_bus', MessageBus::class)
            ->setPublic(true);
        $container->register('reverse_container', ReverseContainer::class)
            ->setPublic(true)
            ->setArguments([
                new Reference('service_container'),
                new Definition(ServiceLocator::class, [[]]),
            ]);
        $container->register('cache.early_expiration_handler', EarlyExpirationHandler::class)
            ->setPublic(true)
            ->setArguments([new Reference('reverse_container')]);

        if ($withCollector) {
            $container->register('data_collector.cache', CacheDataCollector::class)
                ->setPublic(true);
            $container->setAlias('test.data_collector.cache', 'data_collector.cache')
                ->setPublic(true);
            $container->addCompilerPass(new CacheCollectorPass(), PassConfig::TYPE_BEFORE_REMOVING);
        }

        $container->addCompilerPass(new CachePoolPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 32);
        $container->addCompilerPass(new RegisterReverseContainerPass(true));
        $container->addCompilerPass(new CacheTracingPass(), PassConfig::TYPE_BEFORE_REMOVING, 1);
        $container->addCompilerPass(new CachePoolPrunerPass(), PassConfig::TYPE_AFTER_REMOVING);
        $container->addCompilerPass(new RegisterReverseContainerPass(false), PassConfig::TYPE_AFTER_REMOVING);

        return $container;
    }

    private function getEarlyExpirationFactoryTarget(Definition $definition): ?string
    {
        $target = null;

        foreach ($definition->getMethodCalls() as [$method, $args]) {
            if ('setCallbackWrapper' !== $method || !isset($args[0]) || !$args[0] instanceof Definition) {
                continue;
            }

            foreach ($args[0]->getArguments() as $argument) {
                if (!$argument instanceof Definition) {
                    continue;
                }

                $factory = $argument->getFactory();
                if (\is_array($factory) && isset($factory[0]) && $factory[0] instanceof Reference) {
                    $target = (string) $factory[0];
                }
            }
        }

        return $target;
    }

    private function createContainerBuilder(bool $isTracingActive): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->addCompilerPass(new CacheTracingPass());
        $container->setParameter('sentry.tracing.cache.enabled', $isTracingActive);

        $container->register(Sentry::class, Sentry::class);
        $container->register('sentry.tracing.traceable_cache_adapter', TraceableCacheAdapter::class)
            ->setAbstract(true)
            ->setArgument(0, new Reference(Sentry::class))
            ->setArgument(1, null);

        $container->register('sentry.tracing.traceable_tag_aware_cache_adapter', TraceableTagAwareCacheAdapter::class)
            ->setAbstract(true)
            ->setArgument(0, new Reference(Sentry::class))
            ->setArgument(1, null);

        return $container;
    }
}
