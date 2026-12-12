<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tracing\HttpClient;

use Symfony\Component\HttpClient\Response\StreamableInterface;

/**
 * @internal
 */
final class TraceableResponseForV5 extends AbstractTraceableResponse implements StreamableInterface
{
    /**
     * {@inheritdoc}
     *
     * @return mixed
     */
    public function getInfo(?string $type = null)
    {
        return $this->response->getInfo($type);
    }

    /**
     * {@inheritdoc}
     */
    public function toStream(bool $throw = true)
    {
        if (!$this->response instanceof StreamableInterface) {
            throw new \BadMethodCallException(\sprintf('The %s::toStream() method is not supported because the decorated response does not implement the "%s" interface.', self::class, StreamableInterface::class));
        }

        $stream = $this->response->toStream($throw);
        $this->streamed = true;

        return $stream;
    }
}
