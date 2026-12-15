<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\End2End\App;

final class CacheLoader
{
    /**
     * @var int
     */
    public $calls = 0;

    public function __invoke(): string
    {
        ++$this->calls;

        return 'refreshed';
    }
}
