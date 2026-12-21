<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\DependencyInjection\Compiler;

use PHPUnit\Framework\TestCase;
use Sentry\SentryBundle\DependencyInjection\Compiler\MessengerTracingPass;
use Sentry\SentryBundle\Tracing\Messenger\TracingMiddleware;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\MessageBusInterface;

final class MessengerTracingPassTest extends TestCase
{
    protected function setUp(): void
    {
        if (!interface_exists(MessageBusInterface::class)) {
            $this->markTestSkipped('This test requires the "symfony/messenger" Composer package to be installed.');
        }
    }

    public function testProcessAddsTheMiddlewareBeforeSendMessageOfEveryBus(): void
    {
        $container = $this->createContainerBuilder(true);
        $container->setParameter('event.bus.middleware', [
            ['id' => 'add_bus_name_stamp_middleware', 'arguments' => ['event.bus']],
            ['id' => 'send_message', 'arguments' => [true]],
            ['id' => 'handle_message'],
        ]);
        $container->register('event.bus')->addTag('messenger.bus');

        (new MessengerTracingPass())->process($container);

        $this->assertSame([
            ['id' => 'add_bus_name_stamp_middleware', 'arguments' => ['messenger.bus.default']],
            ['id' => 'dispatch_after_current_bus'],
            ['id' => TracingMiddleware::class],
            ['id' => 'send_message'],
            ['id' => 'handle_message'],
        ], $container->getParameter('messenger.bus.default.middleware'));

        $this->assertSame([
            ['id' => 'add_bus_name_stamp_middleware', 'arguments' => ['event.bus']],
            ['id' => TracingMiddleware::class],
            ['id' => 'send_message', 'arguments' => [true]],
            ['id' => 'handle_message'],
        ], $container->getParameter('event.bus.middleware'));
    }

    public function testProcessLeavesBusesWithoutSendMessageUnchanged(): void
    {
        $container = $this->createContainerBuilder(true);
        $container->setParameter('messenger.bus.default.middleware', [['id' => 'handle_message']]);

        (new MessengerTracingPass())->process($container);

        $this->assertSame([['id' => 'handle_message']], $container->getParameter('messenger.bus.default.middleware'));
    }

    public function testProcessDoesNothingWhenMessengerTracingIsDisabled(): void
    {
        $container = $this->createContainerBuilder(false);

        (new MessengerTracingPass())->process($container);

        $this->assertSame([
            ['id' => 'add_bus_name_stamp_middleware', 'arguments' => ['messenger.bus.default']],
            ['id' => 'dispatch_after_current_bus'],
            ['id' => 'send_message'],
            ['id' => 'handle_message'],
        ], $container->getParameter('messenger.bus.default.middleware'));
    }

    private function createContainerBuilder(bool $isMessengerTracingEnabled): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register('messenger.bus.default')->addTag('messenger.bus');
        $container->setParameter('messenger.bus.default.middleware', [
            ['id' => 'add_bus_name_stamp_middleware', 'arguments' => ['messenger.bus.default']],
            ['id' => 'dispatch_after_current_bus'],
            ['id' => 'send_message'],
            ['id' => 'handle_message'],
        ]);

        if ($isMessengerTracingEnabled) {
            $container->register(TracingMiddleware::class, TracingMiddleware::class);
        }

        return $container;
    }
}
