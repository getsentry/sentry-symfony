<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tracing\HttpClient;

/**
 * @internal
 */
final class TraceableHttpClientForV6 extends AbstractTraceableHttpClient
{
    /**
     * {@inheritdoc}
     *
     * @param array<mixed> $options
     */
    public function withOptions(array $options): static
    {
        if (\is_array($options['headers'] ?? null)) {
            $options['headers'] = self::materializeHeaderValues($options['headers']);
        }

        $clone = clone $this;
        $clone->client = $this->client->withOptions($options);
        $clone->defaultHeaders = self::normalizeHeaders($options['headers'] ?? []) + $this->defaultHeaders;
        $clone->defaultBaseUri = $this->getBaseUri($options);

        return $clone;
    }
}
