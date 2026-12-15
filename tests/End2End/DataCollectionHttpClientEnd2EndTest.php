<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\End2End;

use Monolog\Logger;
use Sentry\EventType;
use Sentry\Monolog\BreadcrumbHandler;
use Sentry\SentryBundle\Sentry;
use Sentry\SentryBundle\Tests\End2End\App\KernelWithExtraConfig;
use Sentry\Tracing\TransactionContext;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * @runTestsInSeparateProcesses
 */
final class DataCollectionHttpClientEnd2EndTest extends KernelTestCase
{
    /**
     * @param array<string, mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new KernelWithExtraConfig([
            __DIR__ . '/App/tracing.yml',
            __DIR__ . '/App/config/data_collection/http_client_query_params.yml',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        StubTransport::$events = [];
    }

    public function testHttpClientBreadcrumbsAreFilteredAndUnknownFormatsDropped(): void
    {
        if (!class_exists(HttpClient::class)) {
            $this->markTestSkipped('This test requires symfony/http-client.');
        }

        /** @var Sentry $sentry */
        $sentry = self::bootKernel()->getContainer()->get('test.sentry');
        $transaction = $sentry->startTransaction(TransactionContext::make()->setName('example')->setOp('test'));
        $sentry->setSpan($transaction);

        $url = 'https://example.org/fail?canary_token=c0ffee&bloop=blip&source=repro';
        $filtered = 'https://example.org/fail?canary_token=[Filtered]&bloop=[Filtered]&source=repro';
        $logger = new Logger('http_client', [new BreadcrumbHandler()]);
        $logger->info('Request: "GET ' . $url . '"');
        $logger->info('Response: "{http_code} {url}" {total_time} seconds', [
            'http_code' => 503,
            'url' => $url,
            'total_time' => 0.1,
        ]);
        $logger->info('Try #1 after 1000ms: Idle timeout reached for "' . $url . '".');

        $sentry->captureException(new \RuntimeException('Failed'));
        $transaction->finish();

        $this->assertCount(2, StubTransport::$events);
        [$error, $trace] = StubTransport::$events;
        $this->assertSame(EventType::event(), $error->getType());
        $this->assertSame(EventType::transaction(), $trace->getType());

        foreach ([$error, $trace] as $event) {
            $breadcrumbs = $event->getBreadcrumbs();
            $this->assertCount(2, $breadcrumbs);
            $this->assertSame('Request: "GET ' . $filtered . '"', $breadcrumbs[0]->getMessage());
            $this->assertSame('Response: "{http_code} {url}" {total_time} seconds', $breadcrumbs[1]->getMessage());
            $this->assertSame($filtered, $breadcrumbs[1]->getMetadata()['url']);
            $this->assertSame(503, $breadcrumbs[1]->getMetadata()['http_code']);
        }
    }
}
