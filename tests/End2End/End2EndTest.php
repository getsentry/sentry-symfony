<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\End2End;

use Sentry\Event;
use Sentry\EventType;
use Sentry\SentryBundle\Sentry;
use Sentry\SentryBundle\Tests\End2End\App\Kernel;
use Sentry\State\IsolationScope;
use Symfony\Bundle\FrameworkBundle\Client;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\MessageBusInterface;

if (!class_exists(KernelBrowser::class) && class_exists(Client::class)) {
    class_alias(Client::class, KernelBrowser::class);
}

/**
 * @runTestsInSeparateProcesses
 */
class End2EndTest extends WebTestCase
{
    public const SENT_EVENTS_LOG = '/tmp/sentry_e2e_test_sent_events.log';

    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();

        StubTransport::$events = [];

        file_put_contents(self::SENT_EVENTS_LOG, '');
    }

    public function testGet200(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/200');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatusCode());

        $this->assertEventWasCaptured();
        $this->assertEventCount(1);
    }

    public function testGet200BehindFirewall(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/secured/200');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatusCode());

        $this->assertEventWasCaptured();
        $this->assertEventCount(1);
    }

    public function testGet200WithSubrequest(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/subrequest');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatusCode());

        $this->assertEventWasCaptured();
        $this->assertEventCount(1);
    }

    public function testFailedSubrequestKeepsTheScopeOfTheOuterSubrequest(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/subrequest/failing-subrequest');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatusCode());

        $this->assertEventCount(1);
        $this->assertSame('outer', StubTransport::$events[0]->getTags()['sub_request'] ?? null);
    }

    public function testGet404(): void
    {
        $client = static::createClient(['debug' => false]);

        try {
            $client->request('GET', '/missing-page');

            $response = $client->getResponse();

            $this->assertInstanceOf(Response::class, $response);
            $this->assertSame(404, $response->getStatusCode());
        } catch (\Throwable $exception) {
            if (!$exception instanceof NotFoundHttpException) {
                throw $exception;
            }

            $this->assertSame('No route found for "GET /missing-page"', $exception->getMessage());
        }

        $this->assertEventWasCaptured();
        $this->assertEventCount(1);
    }

    public function testGetBadRequest(): void
    {
        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/bad-request');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(400, $response->getStatusCode());

        $this->assertNoEventWasCaptured();
    }

    public function testGet500(): void
    {
        $client = static::createClient();

        try {
            $client->request('GET', '/exception');

            $response = $client->getResponse();

            $this->assertInstanceOf(Response::class, $response);
            $this->assertSame(500, $response->getStatusCode());
            $this->assertStringContainsString('intentional error', $response->getContent() ?: '');
        } catch (\Throwable $exception) {
            if (!$exception instanceof \RuntimeException) {
                throw $exception;
            }

            $this->assertSame('This is an intentional error', $exception->getMessage());
        }

        $this->assertEventWasCaptured();
        $this->assertEventCount(1);
    }

    /**
     * @requires PHP >= 7.3
     */
    public function testGetFatal(): void
    {
        $client = static::createClient();

        try {
            $client->insulate(true);
            $client->request('GET', '/fatal');

            $response = $client->getResponse();

            $this->assertInstanceOf(Response::class, $response);
            $this->assertSame(500, $response->getStatusCode());
            $this->assertStringNotContainsString('not happen', $response->getContent() ?: '');
        } catch (\RuntimeException $exception) {
            $message = $exception->getMessage();

            $this->assertStringContainsStringIgnoringCase('error', $message);
            $this->assertTrue(
                false !== stripos($message, 'contains 1 abstract method') || false !== stripos($message, 'must implement 1 abstract method'),
                \sprintf('Failed asserting that the exception message contains an abstract method error. Message: %s', $message)
            );
            $this->assertStringContainsStringIgnoringCase('MainController.php', $message);
            $this->assertStringContainsStringIgnoringCase('eval()\'d code on line', $message);
        }

        $this->assertEventCount(1);
    }

    public function testNotice(): void
    {
        $client = static::createClient();

        /** @var Sentry $sentry */
        $sentry = $client->getContainer()->get('test.sentry');
        $sentryClient = $sentry->getClient();

        $this->assertNotNull($sentryClient);

        $this->assertTrue($sentryClient->getOptions()->shouldCaptureSilencedErrors());

        $client->request('GET', '/notice');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatusCode());

        $this->assertEventWasCaptured();
        $this->assertEventCount(1);
    }

    public function testCommand(): void
    {
        $application = new Application(self::bootKernel());

        try {
            $application->doRun(new ArgvInput(['bin/console', 'main-command', '--option1', '--option2=foo', 'bar']), new NullOutput());
        } catch (\RuntimeException $e) {
            $this->assertSame('This is an intentional error', $e->getMessage());
        }

        $this->assertEventCount(1);
        $this->assertCount(1, StubTransport::$events);
        $this->assertSame(
            ['Full command' => 'main-command bar --option1 --option2=foo'],
            StubTransport::$events[0]->getExtra()
        );
    }

    public function testMessengerCaptureHardFailure(): void
    {
        $this->skipIfMessengerIsMissing();

        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/dispatch-unrecoverable-message');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatusCode());

        $this->consumeMessages($client->getKernel());

        $this->assertEventWasCaptured();
    }

    public function testMessengerCaptureSoftFailCanBeDisabled(): void
    {
        $this->skipIfMessengerIsMissing();

        $client = static::createClient(['debug' => false]);

        $client->request('GET', '/dispatch-message');

        $response = $client->getResponse();

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(200, $response->getStatusCode());

        $this->consumeMessages($client->getKernel());

        $this->assertNoEventWasCaptured();
    }

    public function testMessengerIsolatesBreadcrumbsByMessageByDefault(): void
    {
        $this->skipIfMessengerIsMissing();

        $client = static::createClient(['debug' => false]);

        // Create two messages
        $client->request('GET', '/dispatch-unrecoverable-message');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $client->request('GET', '/dispatch-unrecoverable-message');
        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $this->consumeMessages($client->getKernel());
        $this->consumeMessages($client->getKernel());

        $events = StubTransport::$events;
        $this->assertCount(2, $events);

        $firstEventBreadcrumbCount = \count($events[0]->getBreadcrumbs());
        $this->assertGreaterThan(0, $firstEventBreadcrumbCount);
        // Assert that both have the same number of breadcrumbs meaning that each event has isolated breadcrumbs
        $this->assertCount($firstEventBreadcrumbCount, $events[1]->getBreadcrumbs());
    }

    public function testMessengerIsolatesMessagesAndFlushesTelemetryByDefault(): void
    {
        $this->skipIfMessengerIsMissing();

        $client = static::createClient(['debug' => false]);
        $client->request('GET', '/dispatch-unrecoverable-message');
        $client->request('GET', '/dispatch-unrecoverable-message');

        /** @var Sentry $sentry */
        $sentry = $client->getContainer()->get('test.sentry');
        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = $client->getContainer()->get('event_dispatcher');
        $received = 0;
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, static function () use ($sentry, &$received): void {
            if (1 === ++$received) {
                $sentry->getIsolationScope()->setUser(['id' => 'first']);
                $sentry->logger()->info('First message');
                $sentry->metrics()->count('messages', 1);

                return;
            }

            $types = array_map(static function (Event $event): EventType {
                return $event->getType();
            }, StubTransport::$events);
            self::assertContains(EventType::logs(), $types);
            self::assertContains(EventType::metrics(), $types);
        });

        $application = new Application($client->getKernel());
        $application->doRun(new ArgvInput(['bin/console', 'messenger:consume', 'async', '--limit=2', '--time-limit=5']), new NullOutput());

        $this->assertSame(2, $received);
        $events = array_values(array_filter(StubTransport::$events, static function (Event $event): bool {
            return [] !== $event->getExceptions();
        }));
        $this->assertCount(2, $events);
        $this->assertNotNull($events[0]->getUser());
        $this->assertNull($events[1]->getUser());
        foreach ($events as $event) {
            $this->assertSame('messenger:consume', $event->getTags()['console.command']);
            $fullCommand = $event->getExtra()['Full command'];
            $this->assertIsString($fullCommand);
            $this->assertStringContainsString('messenger:consume', $fullCommand);
        }
    }

    public function testSkippedMessageDoesNotLeakScopeIntoNextMessage(): void
    {
        $this->skipIfMessengerIsMissing();

        $client = static::createClient(['debug' => false]);
        $client->request('GET', '/dispatch-unrecoverable-message');
        $client->request('GET', '/dispatch-unrecoverable-message');

        /** @var Sentry $sentry */
        $sentry = $client->getContainer()->get('test.sentry');
        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = $client->getContainer()->get('event_dispatcher');
        $received = 0;
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, static function (WorkerMessageReceivedEvent $event) use ($sentry, &$received): void {
            if (1 === ++$received) {
                $sentry->configureIsolationScope(static function (IsolationScope $scope): void {
                    $scope->setTag('skipped_message', 'yes');
                });
                $event->shouldHandle(false);
            }
        });

        $this->consumeMessages($client->getKernel(), 2);

        $this->assertSame(2, $received);
        $this->assertCount(1, StubTransport::$events);
        $this->assertArrayNotHasKey('skipped_message', StubTransport::$events[0]->getTags());
    }

    public function testMessengerPropagatesTraceFromHttpRequestToConsumedMessage(): void
    {
        $this->skipIfMessengerIsMissing();

        $incomingTraceId = '566e3688a61d4bc888951642d6f14a19';
        $incomingParentSpanId = '566e3688a61d4bc8';

        $client = static::createClient(['debug' => false]);
        $client->request('GET', '/dispatch-unrecoverable-message', [], [], [
            'HTTP_SENTRY_TRACE' => $incomingTraceId . '-' . $incomingParentSpanId . '-1',
            'HTTP_BAGGAGE' => 'sentry-trace_id=' . $incomingTraceId . ',sentry-public_key=public',
        ]);

        $this->assertSame(200, $client->getResponse()->getStatusCode());

        $this->consumeMessages($client->getKernel());

        $errorEvents = array_values(array_filter(StubTransport::$events, static function (Event $event): bool {
            return [] !== $event->getExceptions();
        }));

        $this->assertCount(1, $errorEvents);
        $this->assertSame($incomingTraceId, $errorEvents[0]->getContexts()['trace']['trace_id'] ?? null);
    }

    private function consumeMessages(KernelInterface $kernel, int $limit = 1): void
    {
        $application = new Application($kernel);

        $command = $application->find('messenger:consume');
        $commandTester = new CommandTester($command);
        $commandTester->execute([
            'receivers' => ['async'],
            '--limit' => $limit,
            '--time-limit' => 1,
            '-vvv' => true,
        ]);

        $this->assertSame(0, $commandTester->getStatusCode());
    }

    private function assertEventWasCaptured(): void
    {
        $this->assertNotEmpty(StubTransport::$events, 'No event was captured');
    }

    private function assertEventCount(int $expectedCount): void
    {
        $events = file_get_contents(self::SENT_EVENTS_LOG);
        $this->assertNotFalse($events, 'Cannot read sent events log');
        $listOfEvents = array_filter(explode(StubTransport::SEPARATOR, trim($events)));
        $this->assertCount($expectedCount, $listOfEvents, 'Wrong number of events sent: ' . \PHP_EOL . $events);
    }

    private function assertNoEventWasCaptured(): void
    {
        $this->assertCount(0, StubTransport::$events, 'Some event was captured');
    }

    private function skipIfMessengerIsMissing(): void
    {
        if (!interface_exists(MessageBusInterface::class)) {
            $this->markTestSkipped('Messenger missing');
        }
    }
}
