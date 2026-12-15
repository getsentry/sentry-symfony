<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Integration;

use Sentry\Breadcrumb;
use Sentry\DataCollection\HttpUrlCollector;
use Sentry\DataCollection\KeyValueDataFilter;
use Sentry\Options;

/**
 * Filters URLs in `http_client` breadcrumbs according to `data_collection.url_query_params`
 * (and redacts embedded URL credentials) using {@see HttpUrlCollector}.
 *
 * Only known Symfony HttpClient log formats are accepted:
 * - `Request: "<METHOD> <URL>"`
 * - `Redirecting: "<STATUS> <URL>"`
 * - `Response: "<STATUS> <URL>"` (Symfony 4.4–6.3)
 * - `Response: "{http_code} {url}" {total_time} seconds` and its interpolated form
 *   `Response: "<STATUS> <URL>" <DURATION> seconds` (Symfony 6.4+, along with `url` metadata)
 * - `Try #{count} after {delay}ms, status code: <STATUS>` and its interpolated form
 *   `Try #<COUNT> after <DELAY>ms, status code: <STATUS>` (status-only retry logs, kept as-is)
 *
 * Any other `http_client` breadcrumb (such as retry logs containing exception messages,
 * HTTP/2 push logs, or unrecognized formats) is dropped to avoid leaking unfiltered URLs.
 *
 * @internal
 */
final class HttpClientUrlFilter
{
    private const RESPONSE_MESSAGE_TEMPLATE = 'Response: "{http_code} {url}" {total_time} seconds';

    /**
     * Filter the SDK's copy before application callbacks see it. Symfony's original
     * log records are also used by the application and other handlers.
     */
    public static function configure(Options $options): void
    {
        $beforeBreadcrumb = $options->getBeforeBreadcrumbCallback();
        $options->setBeforeBreadcrumbCallback(static function (Breadcrumb $breadcrumb) use ($options, $beforeBreadcrumb): ?Breadcrumb {
            if ('http_client' === $breadcrumb->getCategory()) {
                $breadcrumb = self::filterBreadcrumb($options, $breadcrumb);
                if (null === $breadcrumb) {
                    return null;
                }
            }

            return $beforeBreadcrumb($breadcrumb);
        });
    }

    private static function filterBreadcrumb(Options $options, Breadcrumb $breadcrumb): ?Breadcrumb
    {
        $data = $breadcrumb->getMetadata();
        $hasUrlMetadata = \array_key_exists('url', $data);
        if ($hasUrlMetadata) {
            if (!\is_string($data['url'])) {
                return null;
            }

            $breadcrumb = $breadcrumb->withMetadata('url', self::filterUrl($options, $data['url']));
        }

        $message = $breadcrumb->getMessage();
        if (null === $message) {
            return $hasUrlMetadata ? $breadcrumb : null;
        }

        $filteredMessage = self::filterMessage($options, $message);
        if (null === $filteredMessage) {
            return null;
        }

        return $filteredMessage === $message ? $breadcrumb : $breadcrumb->withMessage($filteredMessage);
    }

    private static function filterMessage(Options $options, string $message): ?string
    {
        if (self::RESPONSE_MESSAGE_TEMPLATE === $message) {
            return $message;
        }

        if (1 === preg_match('~^Try #(?:\{count\}|\d+) after (?:\{delay\}|\d+)ms, status code: \d+$~', $message)) {
            return $message;
        }

        if (1 === preg_match('~^((?:Request: "[A-Z]+|Redirecting: "\d+|Response: "\d+) )([^"]+)("$)~', $message, $matches)) {
            return $matches[1] . self::filterUrl($options, $matches[2]) . $matches[3];
        }

        if (1 === preg_match('~^(Response: "\d+ )([^"]+)(" \S+ seconds)$~', $message, $matches)) {
            return $matches[1] . self::filterUrl($options, $matches[2]) . $matches[3];
        }

        return null;
    }

    private static function filterUrl(Options $options, string $url): string
    {
        return HttpUrlCollector::collect($options, $url) ?? KeyValueDataFilter::FILTERED_VALUE;
    }
}
