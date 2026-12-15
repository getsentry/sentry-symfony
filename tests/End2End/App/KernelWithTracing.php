<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\End2End\App;

use Symfony\Component\Cache\Messenger\EarlyExpirationDispatcher;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Messenger\MessageBusInterface;

class KernelWithTracing extends Kernel
{
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);

        $loader->load(__DIR__ . '/tracing.yml');

        if (self::VERSION_ID >= 50200 && class_exists(EarlyExpirationDispatcher::class) && interface_exists(MessageBusInterface::class)) {
            $loader->load(__DIR__ . '/tracing_cache_refresh.yml');
        }
    }
}
