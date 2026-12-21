<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\Messenger;

use PHPUnit\Framework\TestCase;
use Sentry\SentryBundle\Messenger\SentryTraceStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Serializer\Serializer as SymfonySerializer;

final class SentryTraceStampTest extends TestCase
{
    /**
     * @dataProvider serializerDataProvider
     */
    public function testStampSurvivesTheTransportSerializer(callable $serializerFactory): void
    {
        if (!interface_exists(MessageBusInterface::class)) {
            $this->markTestSkipped('Messenger missing');
        }

        /** @var SerializerInterface $serializer */
        $serializer = $serializerFactory();
        $stamp = new SentryTraceStamp('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', 'sentry-trace_id=566e3688a61d4bc888951642d6f14a19', 1700000000.5);

        $envelope = $serializer->decode($serializer->encode(new Envelope(new \stdClass(), [$stamp])));

        $this->assertEquals($stamp, $envelope->last(SentryTraceStamp::class));
    }

    public function serializerDataProvider(): \Generator
    {
        yield 'php' => [static function (): SerializerInterface {
            return new PhpSerializer();
        }];

        yield 'symfony' => [function (): SerializerInterface {
            if (!class_exists(SymfonySerializer::class)) {
                $this->markTestSkipped('The symfony/serializer Composer package is not installed.');
            }

            return Serializer::create();
        }];
    }
}
