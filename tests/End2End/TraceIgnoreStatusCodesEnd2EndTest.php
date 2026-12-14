<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\End2End;

use Sentry\EventType;
use Sentry\SentryBundle\Tests\End2End\App\KernelWithExtraConfig;
use Symfony\Bundle\FrameworkBundle\Client;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;

if (!class_exists(KernelBrowser::class) && class_exists(Client::class)) {
    class_alias(Client::class, KernelBrowser::class);
}

/**
 * @runTestsInSeparateProcesses
 */
class TraceIgnoreStatusCodesEnd2EndTest extends WebTestCase
{
    /**
     * @param array{extra_config_files?: list<string>} $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new KernelWithExtraConfig(array_merge([
            __DIR__ . '/App/tracing.yml',
        ], $options['extra_config_files'] ?? []));
    }

    protected function setUp(): void
    {
        parent::setUp();

        StubTransport::$events = [];
    }

    /**
     * @dataProvider defaultStatusCodesDataProvider
     */
    public function testDefaultStatusCodeFiltering(int $statusCode, bool $shouldSend): void
    {
        $client = static::createClient();

        $client->request('GET', '/tracing/status-code/' . $statusCode);

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame($statusCode, $response->getStatusCode());
        $this->assertCount($shouldSend ? 1 : 0, StubTransport::$events);
        if ($shouldSend) {
            $this->assertSame(EventType::transaction(), StubTransport::$events[0]->getType());
        }
    }

    public static function defaultStatusCodesDataProvider(): \Generator
    {
        yield [300, true];
        yield [301, false];
        yield [302, true];
        yield [304, true];
        yield [305, false];
        yield [399, false];
        yield [400, true];
        yield [401, false];
        yield [404, false];
        yield [405, true];
    }

    public function testTransactionWithNotFoundStatusCodeIsSentWhenNoStatusCodesAreIgnored(): void
    {
        $client = static::createClient([
            'extra_config_files' => [__DIR__ . '/App/trace_ignore_status_codes_empty.yml'],
        ]);

        $client->request('GET', '/tracing/status-code/404');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertCount(1, StubTransport::$events, 'Wrong number of events captured');
        $this->assertSame(EventType::transaction(), StubTransport::$events[0]->getType(), 'The captured event is not a transaction');
    }

    public function testTransactionWithIgnoredStatusCodeIsNotSent(): void
    {
        $client = static::createClient([
            'extra_config_files' => [__DIR__ . '/App/trace_ignore_status_codes.yml'],
        ]);

        $client->request('GET', '/tracing/status-code/404');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertCount(0, StubTransport::$events, 'Transaction with an ignored status code should not be sent');
    }

    public function testTransactionWithIgnoredStatusCodeRangeIsNotSent(): void
    {
        $client = static::createClient([
            'extra_config_files' => [__DIR__ . '/App/trace_ignore_status_codes.yml'],
        ]);

        $client->request('GET', '/tracing/status-code/599');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(599, $response->getStatusCode());
        $this->assertCount(0, StubTransport::$events, 'Transaction with a status code in an ignored range should not be sent');
    }

    public function testCustomStatusCodesReplaceTheDefaults(): void
    {
        $client = static::createClient([
            'extra_config_files' => [__DIR__ . '/App/trace_ignore_status_codes.yml'],
        ]);

        $client->request('GET', '/tracing/status-code/401');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertCount(1, StubTransport::$events, 'Wrong number of events captured');
        $this->assertSame(EventType::transaction(), StubTransport::$events[0]->getType());
    }
}
