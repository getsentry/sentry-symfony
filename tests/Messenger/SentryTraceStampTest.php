<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\Messenger;

use PHPUnit\Framework\TestCase;
use Sentry\SentryBundle\Messenger\SentryTraceStamp;
use Sentry\SentryBundle\Tests\EventListener\Fixtures\SendDailyReportMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;

final class SentryTraceStampTest extends TestCase
{
    public function testGettersReturnConfiguredValues(): void
    {
        if (!interface_exists(StampInterface::class)) {
            $this->markTestSkipped('Messenger not supported in this environment.');
        }

        $stamp = new SentryTraceStamp('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', 'sentry-trace_id=566e3688a61d4bc888951642d6f14a19');

        $this->assertSame('566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1', $stamp->getSentryTrace());
        $this->assertSame('sentry-trace_id=566e3688a61d4bc888951642d6f14a19', $stamp->getBaggage());
    }

    /**
     * @dataProvider stampPayloadDataProvider
     */
    public function testRoundTripsThroughPhpSerializer(string $sentryTrace, string $baggage): void
    {
        if (!class_exists(PhpSerializer::class)) {
            $this->markTestSkipped('Messenger PhpSerializer not available.');
        }

        $serializer = new PhpSerializer();
        $encoded = $serializer->encode(new Envelope(new SendDailyReportMessage(), [
            new SentryTraceStamp($sentryTrace, $baggage),
        ]));
        $decoded = $serializer->decode($encoded);

        /** @var SentryTraceStamp|null $stamp */
        $stamp = $decoded->last(SentryTraceStamp::class);

        $this->assertInstanceOf(SentryTraceStamp::class, $stamp);
        $this->assertSame($sentryTrace, $stamp->getSentryTrace());
        $this->assertSame($baggage, $stamp->getBaggage());
    }

    /**
     * @dataProvider symfonySerializerFormatAndPayloadDataProvider
     */
    public function testRoundTripsThroughSymfonySerializer(string $format, string $sentryTrace, string $baggage): void
    {
        if (!class_exists(Serializer::class) || !class_exists(\Symfony\Component\Serializer\Serializer::class)) {
            $this->markTestSkipped('This test requires the "symfony/serializer" Composer package.');
        }

        $serializer = new Serializer(null, $format);
        $encoded = $serializer->encode(new Envelope(new SendDailyReportMessage(), [
            new SentryTraceStamp($sentryTrace, $baggage),
        ]));
        $decoded = $serializer->decode($encoded);

        /** @var SentryTraceStamp|null $stamp */
        $stamp = $decoded->last(SentryTraceStamp::class);

        $this->assertInstanceOf(SentryTraceStamp::class, $stamp);
        $this->assertSame($sentryTrace, $stamp->getSentryTrace());
        $this->assertSame($baggage, $stamp->getBaggage());
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public function stampPayloadDataProvider(): \Generator
    {
        yield 'trace and baggage' => [
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
            'sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-public_key=public',
        ];

        yield 'empty baggage' => [
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8',
            '',
        ];
    }

    /**
     * @return \Generator<string, array{string, string, string}>
     */
    public function symfonySerializerFormatAndPayloadDataProvider(): \Generator
    {
        foreach (['json', 'xml'] as $format) {
            foreach ($this->stampPayloadDataProvider() as $label => $payload) {
                yield $format . ' - ' . $label => [$format, $payload[0], $payload[1]];
            }
        }
    }
}
