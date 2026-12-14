<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\Tracing\HttpClient;

final class CountingJsonPayload implements \JsonSerializable
{
    /**
     * @var int
     */
    public $calls = 0;

    /**
     * @return array{token: string, page: int}
     */
    public function jsonSerialize(): array
    {
        return ['token' => 'secret', 'page' => ++$this->calls];
    }
}
