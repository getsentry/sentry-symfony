<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tracing\HttpClient;

use Sentry\DataCollection\HttpMessageType;
use Sentry\DataCollection\HttpSpanDataCollector;
use Sentry\Options;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanStatus;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @internal
 */
abstract class AbstractTraceableResponse implements ResponseInterface
{
    /**
     * @var ResponseInterface
     */
    protected $response;

    /**
     * @var HttpClientInterface
     */
    protected $client;

    /**
     * @var Span|null
     */
    protected $span;

    /**
     * Whether the wrapped response was handed out as a stream, which then owns it.
     *
     * @var bool
     */
    protected $streamed = false;

    /**
     * The SDK options, or null if no data is collected from the response.
     *
     * @var Options|null
     */
    private $options;

    /**
     * @var bool
     */
    private $responseHeadersCollected = false;

    /**
     * @var bool
     */
    private $responseContentCollected = false;

    public function __construct(HttpClientInterface $client, ResponseInterface $response, ?Span $span, ?Options $options = null)
    {
        $this->client = $client;
        $this->response = $response;
        $this->span = $span;
        $this->options = $options;
    }

    public function __destruct()
    {
        try {
            // A stream returned by toStream() keeps reading the wrapped response after this
            // instance is destructed. Destructing the wrapped response here would make it
            // check the status code and throw, even after toStream(false)
            if (!$this->streamed && method_exists($this->response, '__destruct')) {
                $this->response->__destruct();
            }
        } finally {
            $this->finishSpan();
        }
    }

    public function __sleep(): array
    {
        throw new \BadMethodCallException('Serializing instances of this class is forbidden.');
    }

    public function __wakeup(): void
    {
        throw new \BadMethodCallException('Unserializing instances of this class is forbidden.');
    }

    public function getStatusCode(): int
    {
        return $this->response->getStatusCode();
    }

    public function getHeaders(bool $throw = true): array
    {
        return $this->response->getHeaders($throw);
    }

    public function getContent(bool $throw = true): string
    {
        $content = null;

        try {
            return $content = $this->response->getContent($throw);
        } catch (HttpExceptionInterface $exception) {
            $content = $this->getErrorResponseContent();

            throw $exception;
        } finally {
            $this->finishSpan($content);
        }
    }

    /**
     * @return array<mixed>
     */
    public function toArray(bool $throw = true): array
    {
        $content = null;

        try {
            return $content = $this->response->toArray($throw);
        } catch (HttpExceptionInterface $exception) {
            $content = $this->getErrorResponseContent();

            throw $exception;
        } finally {
            $this->finishSpan($content);
        }
    }

    public function cancel(): void
    {
        $this->response->cancel();
        $this->finishSpan();
    }

    /**
     * @param iterable<AbstractTraceableResponse> $responses
     *
     * @return \Generator<AbstractTraceableResponse, ChunkInterface>
     *
     * @internal
     */
    public static function stream(HttpClientInterface $client, iterable $responses, ?float $timeout): \Generator
    {
        /** @var \SplObjectStorage<ResponseInterface, AbstractTraceableResponse> $traceableMap */
        $traceableMap = new \SplObjectStorage();
        $wrappedResponses = [];

        foreach ($responses as $response) {
            if (!$response instanceof self) {
                throw new \TypeError(\sprintf('"%s::stream()" expects parameter 1 to be an iterable of TraceableResponse objects, "%s" given.', TraceableHttpClient::class, get_debug_type($response)));
            }

            $traceableMap[$response->response] = $response;
            $wrappedResponses[] = $response->response;
        }

        foreach ($client->stream($wrappedResponses, $timeout) as $response => $chunk) {
            $traceableResponse = $traceableMap[$response];
            $traceableResponse->finishSpan();

            yield $traceableResponse => $chunk;
        }
    }

    /**
     * @param array<array-key, mixed>|string|null $content
     */
    private function finishSpan($content = null): void
    {
        if (null === $this->span) {
            return;
        }

        if (null === $this->span->getEndTimestamp()) {
            // We finish the span (which means setting the span end timestamp) first
            // to ensure the measured time is as close as possible to the duration of
            // the HTTP request
            $this->span->finish();

            /** @var int $statusCode */
            $statusCode = $this->response->getInfo('http_code');

            // If the returned status code is 0, it means that this info isn't available
            // yet (e.g. an error happened before the request was sent), hence we cannot
            // determine what happened.
            if (0 === $statusCode) {
                $this->span->setStatus(SpanStatus::unknownError());
            } else {
                $this->span->setStatus(SpanStatus::createFromHttpStatusCode($statusCode));
                $this->span->setData(['http.response.status_code' => $statusCode]);
            }
        }

        $span = $this->span;
        $options = $this->options;
        if (null === $options || !$span->getSampled()) {
            $this->span = null;

            return;
        }

        // The span is kept, as the headers can be received after it finished when streaming,
        // and the content is only collected once the application reads it
        if (!$this->responseHeadersCollected) {
            $this->collectResponseHeaders($span, $options);
        }

        if (null !== $content && !$this->responseContentCollected) {
            $this->collectResponseContent($span, $options, $content);
        }
    }

    private function collectResponseHeaders(Span $span, Options $options): void
    {
        // The headers are not received yet
        if (0 === $this->response->getInfo('http_code')) {
            return;
        }

        $this->responseHeadersCollected = true;
        $responseHeaders = $this->getResponseHeaders();
        $type = HttpMessageType::incomingResponse();

        $span->setData(
            HttpSpanDataCollector::collectHeaders($options, $type, $responseHeaders)
            + HttpSpanDataCollector::collectCookieHeaders($options, $type, $responseHeaders['set-cookie'] ?? [])
        );
    }

    /**
     * Used to retrieve the content of error responses in the case that getContent or toArray
     * was invoked with $throw = true.
     */
    private function getErrorResponseContent(): ?string
    {
        if (null === $this->span || !$this->span->getSampled() || null === $this->options || $this->responseContentCollected) {
            return null;
        }

        if (!$this->options->getDataCollection()->shouldCollectHttpBody(HttpMessageType::incomingResponse())) {
            return null;
        }

        try {
            if (!$this->isResponseBuffered()) {
                return null;
            }

            return $this->response->getContent(false);
        } catch (\Throwable $exception) {
            return null;
        }
    }

    private function isResponseBuffered(): bool
    {
        if (!method_exists($this->response, 'toStream')) {
            return false;
        }

        $stream = $this->response->toStream(false);

        // Symfony's stream reports itself as seekable even without buffering, but only
        // a buffered response can rewind. Leave the first read to the exception handler.
        return \is_resource($stream) && stream_get_meta_data($stream)['seekable'] && rewind($stream);
    }

    /**
     * @param array<array-key, mixed>|string $content The content returned by getContent() or toArray()
     */
    private function collectResponseContent(Span $span, Options $options, $content): void
    {
        $this->responseContentCollected = true;
        $span->setData(HttpSpanDataCollector::collectBody($options, HttpMessageType::incomingResponse(), $content, $this->getResponseHeaders()['content-type'][0] ?? ''));
    }

    /**
     * Reads the headers of the last response from the info, which unlike
     * {@see getHeaders()} neither waits for the response nor throws.
     *
     * @return array<string, string[]>
     */
    private function getResponseHeaders(): array
    {
        $headers = [];
        $headerLines = $this->response->getInfo('response_headers');
        if (!\is_array($headerLines)) {
            return $headers;
        }

        foreach ($headerLines as $headerLine) {
            if (!\is_string($headerLine)) {
                continue;
            }

            // Splits a header line like "Content-Type: application/json; charset=utf-8" into its name and value.
            $header = explode(':', $headerLine, 2);

            if (2 !== \count($header)) {
                $headers = [];

                continue;
            }

            $headers[strtolower(trim($header[0]))][] = trim($header[1]);
        }

        return $headers;
    }
}
