<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\DependencyInjection\Compiler;

use PHPUnit\Framework\TestCase;
use Sentry\SentryBundle\DependencyInjection\Compiler\MessengerTracingPass;
use Sentry\SentryBundle\Sentry;
use Sentry\SentryBundle\Tracing\Messenger\TraceableSendersLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;

final class MessengerTracingPassTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!interface_exists(SendersLocatorInterface::class)) {
            self::markTestSkipped('This test requires the "symfony/messenger" Composer package to be installed.');
        }
    }

    public function testProcessDecoratesSendersLocator(): void
    {
        $container = $this->createContainerBuilder(true, true, true);
        $container->compile();

        $this->assertSame(TraceableSendersLocator::class, $container->getDefinition('messenger.senders_locator')->getClass());
    }

    public function testProcessForwardsRuntimeTracingEnabledEnvVar(): void
    {
        $container = new ContainerBuilder(new EnvPlaceholderParameterBag([
            'env(SENTRY_TRACING)' => 'false',
            'sentry.tracing.enabled' => '%env(bool:SENTRY_TRACING)%',
            'sentry.tracing.messenger.enabled' => true,
        ]));
        $container->addCompilerPass(new MessengerTracingPass());
        $container->register(Sentry::class, Sentry::class)->setPublic(true);
        $container->register('messenger.senders_locator', SendersLocatorInterface::class)->setPublic(true);

        $container->compile();

        $definition = $container->getDefinition('messenger.senders_locator');
        $this->assertSame(TraceableSendersLocator::class, $definition->getClass());
        $this->assertFalse($container->resolveEnvPlaceholders($definition->getArgument(2), true));
    }

    public function testProcessDoesNothingIfSendersLocatorIsMissing(): void
    {
        $container = $this->createContainerBuilder(true, true, false);
        $container->compile();

        $this->assertFalse($container->hasDefinition('messenger.senders_locator'));
        $this->assertFalse($container->hasDefinition(TraceableSendersLocator::class));
    }

    /**
     * @dataProvider processDoesNothingWhenTracingIsDisabledDataProvider
     */
    public function testProcessDoesNothingWhenTracingIsDisabled(bool $isTracingEnabled, bool $isMessengerTracingEnabled): void
    {
        $container = $this->createContainerBuilder($isTracingEnabled, $isMessengerTracingEnabled, true);
        $container->compile();

        $this->assertSame(SendersLocatorInterface::class, $container->getDefinition('messenger.senders_locator')->getClass());
    }

    /**
     * @return \Generator<int, array{bool, bool}>
     */
    public function processDoesNothingWhenTracingIsDisabledDataProvider(): \Generator
    {
        yield [true, false];
        yield [false, false];
        yield [false, true];
    }

    private function createContainerBuilder(bool $isTracingEnabled, bool $isMessengerTracingEnabled, bool $registerSendersLocator): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->addCompilerPass(new MessengerTracingPass());
        $container->setParameter('sentry.tracing.enabled', $isTracingEnabled);
        $container->setParameter('sentry.tracing.messenger.enabled', $isMessengerTracingEnabled);

        $container->register(Sentry::class, Sentry::class)->setPublic(true);

        if ($registerSendersLocator) {
            $container->register('messenger.senders_locator', SendersLocatorInterface::class)->setPublic(true);
        }

        return $container;
    }
}
