<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tracing\HttpClient;

use GuzzleHttp\Psr7\Uri;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Sentry\DataCollection\HttpBodyCollector;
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

        $observedJson = null;
        $jsonBodyLimit = null;
        $childSpan = $span->startChild($context);

        if ($childSpan->getSampled()) {
            // Headers added by the HTTP client itself, e.g. by the `auth_bearer` or `json` options, are not collected
            $requestHeaders = self::normalizeHeaders($headers) + $this->defaultHeaders;
            $type = HttpMessageType::outgoingRequest();

            $childSpan->setData(
                HttpSpanDataCollector::collectHeaders($sdkOptions, $type, $requestHeaders)
                + HttpSpanDataCollector::collectCookieHeaders($sdkOptions, $type, $requestHeaders['cookie'] ?? [])
            );

            if (!isset($options['json'])) {
                // Bodies given as closures, resources or iterables are skipped by the collector without being read
                $childSpan->setData(HttpSpanDataCollector::collectBody($sdkOptions, $type, $options['body'] ?? null, $requestHeaders['content-type'][0] ?? ''));
            } elseif (null !== ($jsonBodyLimit = self::getJsonBodyLimit($sdkOptions, $type))) {
                // Wrap JsonSerializable values so the HTTP client serializes them once while recording the output for the span
                $observedJson = JsonSerializationObserver::wrap($options['json'], $jsonBodyLimit);
                if (null !== $observedJson) {
                    $options['json'] = $observedJson;
                }
            }
        }

        if (self::shouldAttachTracingHeaders($sdkOptions, $uri)) {
            $headers['baggage'] = $childSpan->toBaggage();
            $headers['sentry-trace'] = $childSpan->toTraceparent();
        }

        $options['headers'] = $headers;

        $response = $this->client->request($method, $url, $options);
        if (null !== $observedJson && null !== $jsonBodyLimit) {
            // Collect the JSON body only after the HTTP client has validated and serialized the request
            $body = JsonSerializationObserver::encode($observedJson, $jsonBodyLimit);
            if (null !== $body) {
                $childSpan->setData(HttpSpanDataCollector::collectBody($sdkOptions, HttpMessageType::outgoingRequest(), $body, 'application/json'));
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

    private static function getJsonBodyLimit(Options $sdkOptions, HttpMessageType $type): ?int
    {
        if (!$sdkOptions->getDataCollection()->shouldCollectHttpBody($type)) {
            return null;
        }

        switch ($sdkOptions->getMaxRequestBodySize()) {
            case 'never':
                return null;
            case 'small':
                return 1000;
            case 'medium':
                return 10000;
            default:
                return HttpBodyCollector::MAX_HTTP_BODY_LENGTH;
        }
    }

    private static function shouldAttachTracingHeaders(Options $sdkOptions, Uri $uri): bool
    {
        // Check if the request destination is allow listed in the trace_propagation_targets option.
        return null === $sdkOptions->getTracePropagationTargets()
            || \in_array($uri->getHost(), $sdkOptions->getTracePropagationTargets());
    }
}
