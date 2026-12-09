<?php

declare(strict_types=1);

use Sentry\SentryBundle\Tests\DependencyInjection\Fixtures\StubEnvVarLoader;
use Symfony\Component\DependencyInjection\EnvVarProcessor;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

return static function (ContainerConfigurator $container): void {
    $container->extension('sentry', []);

    $container->services()
        ->set(StubEnvVarLoader::class)
        ->tag('container.env_var_loader')
        ->args([['SENTRY_RELEASE' => '1.0.x-dev']])

        ->set(EnvVarProcessor::class)
        ->tag('container.env_var_processor')
        ->args([
            // @phpstan-ignore function.notFound (ref() is the fallback for Symfony < 5.1, which has no service(); it was removed in 6.0)
            function_exists('Symfony\\Component\\DependencyInjection\\Loader\\Configurator\\service') ? service('service_container') : \Symfony\Component\DependencyInjection\Loader\Configurator\ref('service_container'),
            tagged_iterator('container.env_var_loader'),
        ]);
};
