<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Sentry\Breadcrumb;
use Sentry\Options;
use Sentry\SentryBundle\Integration\HttpClientUrlFilter;

final class HttpClientUrlFilterTest extends TestCase
{
    /**
     * @dataProvider knownMessageFormatsDataProvider
     *
     * @param array<string, mixed> $dataCollection
     */
    public function testKnownHttpClientBreadcrumbFormatsAreFiltered(array $dataCollection, string $message, string $url, string $expectedMessage, string $expectedUrl): void
    {
        $options = new Options(['data_collection' => $dataCollection]);
        HttpClientUrlFilter::configure($options);

        $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'http_client', $message, ['url' => $url]);
        $filtered = ($options->getBeforeBreadcrumbCallback())($breadcrumb);

        $this->assertNotNull($filtered);
        $this->assertSame($expectedMessage, $filtered->getMessage());
        $this->assertSame($expectedUrl, $filtered->getMetadata()['url']);
        $this->assertSame($message, $breadcrumb->getMessage());
        $this->assertSame($url, $breadcrumb->getMetadata()['url']);
        $this->assertSame($breadcrumb->getTimestamp(), $filtered->getTimestamp());
    }

    /**
     * @return \Generator<mixed>
     */
    public function knownMessageFormatsDataProvider(): \Generator
    {
        $url = 'https://example.org/path?%74oken=secret&a=1&a=2&q=a%20b%26c#part';
        $defaultFiltered = 'https://example.org/path?%74oken=[Filtered]&a=1&a=2&q=a%20b%26c#part';
        $allowListFiltered = 'https://example.org/path?%74oken=[Filtered]&a=[Filtered]&a=[Filtered]&q=a%20b%26c#part';
        $offFiltered = 'https://example.org/path#part';

        yield 'request default' => [
            [],
            'Request: "GET ' . $url . '"',
            $url,
            'Request: "GET ' . $defaultFiltered . '"',
            $defaultFiltered,
        ];
        yield 'redirecting allow list' => [
            ['url_query_params' => ['mode' => 'allowList', 'terms' => ['q', 'token']]],
            'Redirecting: "302 ' . $url . '"',
            $url,
            'Redirecting: "302 ' . $allowListFiltered . '"',
            $allowListFiltered,
        ];
        yield 'legacy response off' => [
            ['url_query_params' => ['mode' => 'off']],
            'Response: "503 ' . $url . '"',
            $url,
            'Response: "503 ' . $offFiltered . '"',
            $offFiltered,
        ];
        yield 'interpolated response with duration' => [
            [],
            'Response: "503 ' . $url . '" 0.1 seconds',
            $url,
            'Response: "503 ' . $defaultFiltered . '" 0.1 seconds',
            $defaultFiltered,
        ];
        yield 'response template with url metadata' => [
            [],
            'Response: "{http_code} {url}" {total_time} seconds',
            $url,
            'Response: "{http_code} {url}" {total_time} seconds',
            $defaultFiltered,
        ];
        yield 'userinfo without query string' => [
            [],
            'Request: "POST https://user:secret@example.org/path"',
            'https://user:secret@example.org/path',
            'Request: "POST https://[Filtered]:[Filtered]@example.org/path"',
            'https://[Filtered]:[Filtered]@example.org/path',
        ];
        yield 'malformed URL fails closed' => [
            [],
            'Request: "GET https://:invalid?token=secret"',
            'https://:invalid?token=secret',
            'Request: "GET [Filtered]"',
            '[Filtered]',
        ];
    }

    /**
     * @dataProvider unrecognizedHttpClientBreadcrumbsDataProvider
     *
     * @param array<string, mixed> $metadata
     */
    public function testUnrecognizedHttpClientBreadcrumbsAreDropped(?string $message, array $metadata): void
    {
        $called = false;
        $options = new Options(['before_breadcrumb' => static function (Breadcrumb $breadcrumb) use (&$called): Breadcrumb {
            $called = true;

            return $breadcrumb;
        }]);
        HttpClientUrlFilter::configure($options);

        $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'http_client', $message, $metadata);

        $this->assertNull(($options->getBeforeBreadcrumbCallback())($breadcrumb));
        $this->assertFalse($called);
    }

    /**
     * @return \Generator<mixed>
     */
    public function unrecognizedHttpClientBreadcrumbsDataProvider(): \Generator
    {
        yield 'retryable client message' => [
            'Try #1 after 1000ms: Idle timeout reached for "https://example.org/?token=secret".',
            ['count' => 1, 'delay' => 1000],
        ];
        yield 'pushed response debug message' => [
            'Unused pushed response: "https://example.org/?token=secret"',
            [],
        ];
        yield 'fopen notice' => [
            'fopen(): Content-type not specified for "https://example.org/?token=secret".',
            [],
        ];
        yield 'unknown message' => [
            'Custom message https://example.org/?token=secret',
            [],
        ];
        yield 'null message without url metadata' => [
            null,
            [],
        ];
        yield 'non-string url metadata' => [
            'Response: "{http_code} {url}" {total_time} seconds',
            ['url' => ['https://example.org/?token=secret']],
        ];
    }

    public function testOtherChannelsAreLeftAlone(): void
    {
        $options = new Options();
        HttpClientUrlFilter::configure($options);
        $message = 'Request: "GET https://example.org/?token=original"';

        $appBreadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'app', $message, ['url' => 'https://example.org/?token=original']);
        $this->assertSame($appBreadcrumb, ($options->getBeforeBreadcrumbCallback())($appBreadcrumb));
    }

    /**
     * @dataProvider retryStatusBreadcrumbsDataProvider
     */
    public function testStatusOnlyRetryBreadcrumbsAreKeptUnchanged(string $message): void
    {
        $options = new Options();
        HttpClientUrlFilter::configure($options);
        $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'http_client', $message, ['count' => 1, 'delay' => 1000]);

        $this->assertSame($breadcrumb, ($options->getBeforeBreadcrumbCallback())($breadcrumb));
    }

    /**
     * @return \Generator<mixed>
     */
    public function retryStatusBreadcrumbsDataProvider(): \Generator
    {
        yield 'template' => ['Try #{count} after {delay}ms, status code: 503'];
        yield 'interpolated' => ['Try #1 after 1000ms, status code: 503'];
    }

    public function testBeforeBreadcrumbCanDropTheFilteredBreadcrumb(): void
    {
        $options = new Options(['before_breadcrumb' => function (Breadcrumb $breadcrumb): ?Breadcrumb {
            $this->assertSame('https://example.org/?token=[Filtered]', $breadcrumb->getMetadata()['url']);

            return null;
        }]);
        HttpClientUrlFilter::configure($options);
        $breadcrumb = new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_DEFAULT, 'http_client', null, ['url' => 'https://example.org/?token=secret']);

        $this->assertNull(($options->getBeforeBreadcrumbCallback())($breadcrumb));
    }
}
