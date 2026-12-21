<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\Tracing\Messenger;

use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\SentryBundle\Messenger\SentryTraceStamp;
use Sentry\SentryBundle\Sentry;
use Sentry\SentryBundle\Tracing\Messenger\TraceStampListener;
use Sentry\SentrySdk;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;

final class TraceStampListenerTest extends TestCase
{
    /**
     * @var Sentry
     */
    private $sentry;

    /**
     * @var Transaction
     */
    private $transaction;

    protected function setUp(): void
    {
        if (!interface_exists(MessageBusInterface::class)) {
            $this->markTestSkipped('Messenger missing');
        }

        SentrySdk::init(ClientBuilder::create([
            'dsn' => 'https://public@example.invalid/1',
            'default_integrations' => false,
            'traces_sample_rate' => 1.0,
        ])->getClient());

        $this->sentry = new Sentry();
        $this->transaction = $this->sentry->startTransaction(TransactionContext::make()->setName('GET /'));
        $this->sentry->setSpan($this->transaction);
    }

    public function testMessageSentToTransportCarriesTheActiveTrace(): void
    {
        $sent = $this->dispatch(['async' => $this->createSender()]);

        $stamp = $sent->last(SentryTraceStamp::class);
        $this->assertInstanceOf(SentryTraceStamp::class, $stamp);
        $this->assertSame($this->transaction->toTraceparent(), $stamp->getSentryTrace());
        $this->assertSame($this->transaction->toBaggage(), $stamp->getBaggage());
        $this->assertNotNull($stamp->getPublishedAt());
    }

    public function testMessageSentOnlyToTheSyncTransportCarriesNoTrace(): void
    {
        $sent = $this->dispatch(['sync' => new SyncTransport(new MessageBus())]);

        $this->assertNull($sent->last(SentryTraceStamp::class));
    }

    public function testMessageCarriesNoTraceWhenTracingIsDisabled(): void
    {
        $sent = $this->dispatch(['async' => $this->createSender()], false);

        $this->assertNull($sent->last(SentryTraceStamp::class));
    }

    /**
     * @param array<string, SenderInterface> $senders
     */
    private function dispatch(array $senders, bool $enabled = true): Envelope
    {
        $sendersLocator = $this->createMock(SendersLocatorInterface::class);
        $sendersLocator->method('getSenders')->willReturnCallback(static function () use ($senders): iterable {
            yield from $senders;
        });

        $listener = new TraceStampListener($this->sentry, $enabled, $sendersLocator);
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(SendMessageToTransportsEvent::class, [$listener, 'handleSendMessageToTransportsEvent']);

        return (new MessageBus([new SendMessageMiddleware($sendersLocator, $dispatcher)]))->dispatch(new \stdClass());
    }

    private function createSender(): SenderInterface
    {
        $sender = $this->createMock(SenderInterface::class);
        $sender->method('send')->willReturnArgument(0);

        return $sender;
    }
}
