<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests;

use PHPUnit\Framework\TestCase;
use Sentry\Attachment\Attachment;
use Sentry\CheckInStatus;
use Sentry\ClientBuilder;
use Sentry\ClientInterface;
use Sentry\Event;
use Sentry\EventId;
use Sentry\Integration\EnvironmentIntegration;
use Sentry\Logs\Logs;
use Sentry\Metrics\Metrics;
use Sentry\NoOpClient;
use Sentry\Profiling\Profiles;
use Sentry\SentryBundle\Sentry;
use Sentry\SentrySdk;
use Sentry\Severity;
use Sentry\State\IsolationScope;
use Sentry\Tracing\SpanContext;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

final class SentryTest extends TestCase
{
    protected function setUp(): void
    {
        SentrySdk::init(new NoOpClient());
        SentrySdk::getGlobalScope()->clear();
    }

    protected function tearDown(): void
    {
        SentrySdk::endContext();
        SentrySdk::init(new NoOpClient());
        SentrySdk::getGlobalScope()->clear();
    }

    public function testClientAndScopeAccessors(): void
    {
        $sentry = new Sentry();
        $client = $this->createMock(ClientInterface::class);
        $integration = new EnvironmentIntegration();
        $client->method('getIntegration')
            ->with(EnvironmentIntegration::class)
            ->willReturn($integration);

        $sentry->bindClient($client);

        $this->assertSame($client, $sentry->getClient());
        $this->assertSame(SentrySdk::getGlobalScope(), $sentry->getGlobalScope());
        $this->assertSame(SentrySdk::getIsolationScope(), $sentry->getIsolationScope());
        $this->assertSame($integration, $sentry->getIntegration(EnvironmentIntegration::class));

        $customScope = new IsolationScope();
        $customClient = $this->createMock(ClientInterface::class);
        $customScope->setClient($customClient);
        $this->assertSame($customClient, $sentry->getClient($customScope));

        $sentry->bindClient(null);
        $this->assertInstanceOf(NoOpClient::class, $sentry->getClient());
    }

    public function testScopeLifecycleMethods(): void
    {
        $sentry = new Sentry();
        $baseScope = $sentry->getIsolationScope();

        $receivedScope = null;
        $sentry->configureIsolationScope(static function (IsolationScope $scope) use (&$receivedScope): void {
            $receivedScope = $scope;
            $scope->setTag('initial', '1');
        });
        $this->assertSame($baseScope, $receivedScope);

        $pushedScope = $sentry->pushIsolationScope();
        $this->assertNotSame($baseScope, $pushedScope);
        $this->assertSame($pushedScope, $sentry->getIsolationScope());
        $sentry->configureIsolationScope(static function (IsolationScope $scope) use ($pushedScope): void {
            self::assertSame($pushedScope, $scope);
        });
        $this->assertTrue($sentry->popIsolationScope());
        $this->assertSame($baseScope, $sentry->getIsolationScope());

        $result = $sentry->withIsolationScope(static function (IsolationScope $scope) use ($baseScope): string {
            self::assertNotSame($baseScope, $scope);

            return 'done';
        });
        $this->assertSame('done', $result);
        $this->assertSame($baseScope, $sentry->getIsolationScope());
    }

    public function testContextLifecycleMethods(): void
    {
        $sentry = new Sentry();
        $outerScope = $sentry->getIsolationScope();

        $sentry->startContext();
        $this->assertNotSame($outerScope, $sentry->getIsolationScope());
        $sentry->endContext();
        $this->assertSame($outerScope, $sentry->getIsolationScope());

        $result = $sentry->withContext(static function () use ($sentry, $outerScope): string {
            self::assertNotSame($outerScope, $sentry->getIsolationScope());

            return 'ctx';
        });
        $this->assertSame('ctx', $result);
        $this->assertSame($outerScope, $sentry->getIsolationScope());
    }

    public function testCaptureAndScopeDataMethods(): void
    {
        $transport = new class implements TransportInterface {
            /**
             * @var array<int, Event>
             */
            public $events = [];

            public function send(Event $event): Result
            {
                $this->events[] = $event;

                return new Result(ResultStatus::success(), $event);
            }

            public function close(?int $timeout = null): Result
            {
                return new Result(ResultStatus::success());
            }
        };

        $client = ClientBuilder::create([
            'dsn' => 'https://public@example.com/1',
            'default_integrations' => false,
            'transport' => $transport,
        ])->getClient();

        $sentry = new Sentry();
        $sentry->bindClient($client);

        $sentry->addBreadcrumb('auth', 'User logged in');
        $sentry->addFeatureFlag('flag-a', true);
        $sentry->addFeatureFlag('flag-invalid', 'not-a-bool');
        $sentry->addAttachment(Attachment::fromBytes('hello.txt', 'hello'));

        $messageId = $sentry->captureMessage('hello', Severity::info());
        $this->assertInstanceOf(EventId::class, $messageId);
        $this->assertSame($messageId, $sentry->getLastEventId());

        $exceptionId = $sentry->captureException(new \RuntimeException('boom'));
        $this->assertInstanceOf(EventId::class, $exceptionId);

        $eventId = $sentry->captureEvent(Event::createEvent());
        $this->assertInstanceOf(EventId::class, $eventId);

        $this->assertNull($sentry->captureLastError());

        $checkInId = $sentry->captureCheckIn('nightly-job', CheckInStatus::ok(), 1.5);
        $this->assertNotNull($checkInId);

        $monitorResult = $sentry->withMonitor('monitored-job', static function (): string {
            return 'ok';
        });
        $this->assertSame('ok', $monitorResult);

        $this->assertCount(6, $transport->events);
        $this->assertCount(1, $transport->events[0]->getBreadcrumbs());
        $this->assertSame('hello.txt', $transport->events[0]->getAttachments()[0]->getFilename());
        $this->assertSame('https://example.com/api/1/integration/otlp/v1/traces/', $sentry->getOtlpTracesEndpointUrl());
    }

    public function testTracingAndSubsystems(): void
    {
        $client = ClientBuilder::create([
            'dsn' => 'https://public@example.com/1',
            'default_integrations' => false,
            'traces_sample_rate' => 1.0,
        ])->getClient();

        $sentry = new Sentry();
        $sentry->bindClient($client);

        $context = $sentry->continueTrace(
            '566e3688a61d4bc888951642d6f14a19-566e3688a61d4bc8-1',
            'sentry-trace_id=566e3688a61d4bc888951642d6f14a19,sentry-public_key=public'
        );
        $transaction = $sentry->startTransaction($context);

        $this->assertSame($sentry, $sentry->setSpan($transaction));
        $this->assertSame($transaction, $sentry->getTransaction());
        $this->assertSame($transaction, $sentry->getSpan());
        $this->assertStringContainsString('566e3688a61d4bc888951642d6f14a19', $sentry->getTraceparent());
        $this->assertStringContainsString('sentry-trace_id=566e3688a61d4bc888951642d6f14a19', $sentry->getBaggage());

        $traced = $sentry->trace(static function (IsolationScope $scope): string {
            self::assertNotNull($scope->getSpan());

            return 'traced';
        }, SpanContext::make()->setOp('test.op'));
        $this->assertSame('traced', $traced);

        $this->assertSame(Logs::getInstance(), $sentry->logger());
        $this->assertSame(Metrics::getInstance(), $sentry->metrics());
        $this->assertSame(Profiles::getInstance(), $sentry->profiler());

        $sentry->flush();
        $sentry->flush(2);
    }
}
