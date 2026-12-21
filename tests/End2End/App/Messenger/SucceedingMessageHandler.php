<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\End2End\App\Messenger;

class SucceedingMessageHandler
{
    public function __invoke(SucceedingMessage $message): void
    {
    }
}
