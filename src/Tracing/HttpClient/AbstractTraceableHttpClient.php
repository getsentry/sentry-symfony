<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tracing\HttpClient;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Sentry\DataCollection\HttpMessageType;
use Sentry\DataCollection\HttpSpanDataCollector;
use Sentry\DataCollection\HttpUrlCollector;
use Sentry\Options;
use Sentry\SentryBundle\Sentry;
use Sentry\Tracing\SpanContext;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;

use function Sentry\getBaggage;
use function Sentry\getTraceparent;

/**
 * This is an implementation of the {@see HttpClientInterface} that decorates
 * an existing http client to support distributed tracing capabilities.
 *
 * @internal
 */
abstract class AbstractTraceableHttpClient implements HttpClientInterface, ResetInterface, LoggerAwareInterface
{
    /**
     * @var HttpClientInterface
     */
    protected $client;

    /**
     * @var Sentry
     */
    protected $sentry;

    /**
     * @var array<string, string[]>
     */
    protected $defaultHeaders;

    /**
     * @var string|null
     */
    protected $defaultBaseUri;

    /**
     * @param array<array-key, mixed> $defaultHeaders
     */
    public function __construct(HttpClientInterface $client, Sentry $sentry, array $defaultHeaders = [])
    {
        $this->client = $client;
        $this->sentry = $sentry;
        $this->defaultHeaders = self::normalizeHeaders($defaultHeaders);
    }

    /**
     * {@inheritdoc}
     *
     * @param array<array-key, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $uri = new Uri($url);
        $baseUri = $this->getBaseUri($options);
        if ('' === $uri->getScheme() && null !== $baseUri) {
            try {
                $parsedBaseUri = new Uri($baseUri);
                if ('' !== $parsedBaseUri->getScheme() && '' !== $parsedBaseUri->getHost()) {
                    $uri = UriResolver::resolve($parsedBaseUri, $uri);
                }
            } catch (\InvalidArgumentException|\RuntimeException $exception) {
                // Leave validation of the base URI to the decorated client.
            }
        }

        /** @var array<array-key, mixed> $headers */
        $headers = $options['headers'] ?? [];

        $span = $this->sentry->getSpan();
        $sdkOptions = $this->sentry->getClient()->getOptions();

        if (null === $span) {
            if (self::shouldAttachTracingHeaders($sdkOptions, $uri)) {
                $headers['baggage'] = getBaggage();
                $headers['sentry-trace'] = getTraceparent();
            }

            $options['headers'] = $headers;

            return new TraceableResponse($this->client, $this->client->request($method, $url, $options), $span);
        }

        $partialUri = Uri::fromParts([
            'scheme' => $uri->getScheme(),
            'host' => $uri->getHost(),
            'port' => $uri->getPort(),
            'path' => $uri->getPath(),
        ]);

        $context = SpanContext::make()
            ->setOp('http.client')
            ->setOrigin('auto.http.client')
            ->setDescription($method . ' ' . (string) $partialUri);

        $contextData = [
            'http.url' => (string) $partialUri,
            'http.request.method' => $method,
        ];

        $queryString = HttpUrlCollector::collectQueryString($sdkOptions, $uri->getQuery());
        if (null !== $queryString) {
            $contextData['http.query'] = $queryString;
        }

        if ('' !== $uri->getFragment()) {
            $contextData['http.fragment'] = $uri->getFragment();
        }

        $fullUrl = HttpUrlCollector::collect($sdkOptions, $uri);
        if (null !== $fullUrl) {
            $contextData['url.full'] = $fullUrl;
        }

        $context->setData($contextData);

        $childSpan = $span->startChild($context);

        $shouldCollectJson = false;
        $type = HttpMessageType::outgoingRequest();

        if ($childSpan->getSampled()) {
            $headers = self::materializeHeaderValues($headers);

            // Headers added by the HTTP client itself, e.g. by the `auth_bearer` or `json` options, are not collected
            $requestHeaders = self::normalizeHeaders($headers) + $this->defaultHeaders;

            $childSpan->setData(
                HttpSpanDataCollector::collectHeaders($sdkOptions, $type, $requestHeaders)
                + HttpSpanDataCollector::collectCookieHeaders($sdkOptions, $type, $requestHeaders['cookie'] ?? [])
            );

            if (!isset($options['json'])) {
                // Bodies given as closures, resources or iterables are skipped by the collector without being read
                $childSpan->setData(HttpSpanDataCollector::collectBody($sdkOptions, $type, $options['body'] ?? null, $requestHeaders['content-type'][0] ?? ''));
            } else {
                $shouldCollectJson = $sdkOptions->getDataCollection()->shouldCollectHttpBody($type) && 'never' !== $sdkOptions->getMaxRequestBodySize();
            }
        }

        if (self::shouldAttachTracingHeaders($sdkOptions, $uri)) {
            $headers['baggage'] = $childSpan->toBaggage();
            $headers['sentry-trace'] = $childSpan->toTraceparent();
        }

        $options['headers'] = $headers;

        $response = $this->client->request($method, $url, $options);

        if ($shouldCollectJson) {
            // Match Symfony's encoding for the size check before the SDK filters the body
            $body = json_encode($options['json'], \JSON_HEX_TAG | \JSON_HEX_APOS | \JSON_HEX_AMP | \JSON_HEX_QUOT | \JSON_PRESERVE_ZERO_FRACTION);
            if (false !== $body) {
                $childSpan->setData(HttpSpanDataCollector::collectBody($sdkOptions, $type, $body, 'application/json'));
            }
        }

        return new TraceableResponse($this->client, $response, $childSpan, $childSpan->getSampled() ? $sdkOptions : null);
    }

    /**
     * {@inheritdoc}
     */
    public function stream($responses, ?float $timeout = null): ResponseStreamInterface
    {
        if ($responses instanceof AbstractTraceableResponse) {
            $responses = [$responses];
        } elseif (!is_iterable($responses)) {
            throw new \TypeError(\sprintf('"%s()" expects parameter 1 to be an iterable of TraceableResponse objects, "%s" given.', __METHOD__, get_debug_type($responses)));
        }

        return new ResponseStream(AbstractTraceableResponse::stream($this->client, $responses, $timeout));
    }

    public function reset(): void
    {
        if ($this->client instanceof ResetInterface) {
            $this->client->reset();
        }
    }

    /**
     * {@inheritdoc}
     */
    public function setLogger(LoggerInterface $logger): void
    {
        if ($this->client instanceof LoggerAwareInterface) {
            $this->client->setLogger($logger);
        }
    }

    /**
     * Both the HTTP client and the span collector read these values. A generator
     * can only be read once, and its keys are irrelevant to the order of the values.
     *
     * @param array<array-key, mixed> $headers
     *
     * @return array<array-key, mixed>
     */
    protected static function materializeHeaderValues(array $headers): array
    {
        foreach ($headers as $name => $values) {
            if (\is_string($name) && $values instanceof \Traversable && !method_exists($values, '__toString')) {
                $headers[$name] = iterator_to_array($values, false);
            }
        }

        return $headers;
    }

    /**
     * @param mixed $headers
     *
     * @return array<string, string[]>
     */
    protected static function normalizeHeaders($headers): array
    {
        $normalizedHeaders = [];
        if (!is_iterable($headers)) {
            return $normalizedHeaders;
        }

        /** @var mixed $values */
        foreach ($headers as $name => $values) {
            if (\is_object($values) && method_exists($values, '__toString')) {
                $values = (string) $values;
            }

            if (\is_int($name)) {
                if (!\is_string($values)) {
                    continue;
                }

                $headerLine = explode(':', $values, 2);

                if (2 !== \count($headerLine)) {
                    continue;
                }

                [$name, $values] = $headerLine;
                $values = [ltrim($values)];
            } elseif (!is_iterable($values)) {
                $values = [$values];
            }

            $name = strtolower((string) $name);
            $normalizedHeaders[$name] = [];

            /** @var mixed $value */
            foreach ($values as $value) {
                if (\is_scalar($value) || (\is_object($value) && method_exists($value, '__toString'))) {
                    $normalizedHeaders[$name][] = (string) $value;
                }
            }
        }

        return $normalizedHeaders;
    }

    /**
     * @param array<array-key, mixed> $options
     */
    protected function getBaseUri(array $options): ?string
    {
        if (!\array_key_exists('base_uri', $options)) {
            return $this->defaultBaseUri;
        }

        return \is_string($options['base_uri']) ? $options['base_uri'] : null;
    }

    private static function shouldAttachTracingHeaders(Options $sdkOptions, UriInterface $uri): bool
    {
        // Check if the request destination is allow listed in the trace_propagation_targets option.
        return null === $sdkOptions->getTracePropagationTargets()
            || \in_array($uri->getHost(), $sdkOptions->getTracePropagationTargets());
    }
}
