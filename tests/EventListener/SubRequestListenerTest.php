<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\EventListener;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Sentry\SentryBundle\EventListener\KernelEventForwardCompatibilityTrait;
use Sentry\SentryBundle\EventListener\SubRequestListener;
use Sentry\SentryBundle\Sentry;
use Sentry\State\IsolationScope;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

class SubRequestListenerTest extends TestCase
{
    use KernelEventForwardCompatibilityTrait;

    /**
     * @var MockObject&Sentry
     */
    private $sentry;

    /**
     * @var SubRequestListener
     */
    private $listener;

    protected function setUp(): void
    {
        $this->sentry = $this->createMock(Sentry::class);
        $this->listener = new SubRequestListener($this->sentry);
    }

    /**
     * @dataProvider handleKernelRequestEventDataProvider
     */
    public function testHandleKernelRequestEvent(RequestEvent $event): void
    {
        $this->sentry->expects($this->isMainRequest($event) ? $this->never() : $this->once())
            ->method('pushIsolationScope')
            ->willReturn(new IsolationScope());

        $this->listener->handleKernelRequestEvent($event);
    }

    /**
     * @return \Generator<mixed>
     */
    public function handleKernelRequestEventDataProvider(): \Generator
    {
        yield [
            new RequestEvent($this->createMock(HttpKernelInterface::class), new Request(), $this->getMainRequestType()),
        ];

        yield [
            new RequestEvent($this->createMock(HttpKernelInterface::class), new Request(), HttpKernelInterface::SUB_REQUEST),
        ];
    }

    /**
     * @dataProvider handleKernelFinishRequestEventDataProvider
     *
     * @param FinishRequestEvent $event
     */
    public function testHandleKernelFinishRequestEvent($event): void
    {
        $this->sentry->method('pushIsolationScope')
            ->willReturn(new IsolationScope());

        $this->sentry->expects($this->isMainRequest($event) ? $this->never() : $this->once())
            ->method('popIsolationScope');

        $this->listener->handleKernelRequestEvent(new RequestEvent($event->getKernel(), $event->getRequest(), $event->getRequestType()));
        $this->listener->handleKernelFinishRequestEvent($event);
    }

    public function testHandleKernelFinishRequestEventDoesNotPopScopeIfNoneWasPushedForTheSubRequest(): void
    {
        $this->sentry->expects($this->never())
            ->method('popIsolationScope');

        $this->listener->handleKernelFinishRequestEvent(new FinishRequestEvent(
            $this->createMock(HttpKernelInterface::class),
            new Request(),
            HttpKernelInterface::SUB_REQUEST
        ));
    }

    /**
     * @return \Generator<mixed>
     */
    public function handleKernelFinishRequestEventDataProvider(): \Generator
    {
        yield [
            new FinishRequestEvent($this->createMock(HttpKernelInterface::class), new Request(), $this->getMainRequestType()),
        ];

        yield [
            new FinishRequestEvent($this->createMock(HttpKernelInterface::class), new Request(), HttpKernelInterface::SUB_REQUEST),
        ];
    }

    private function getMainRequestType(): int
    {
        return (int) \constant(
            \defined(HttpKernelInterface::class . '::MAIN_REQUEST')
                ? HttpKernelInterface::class . '::MAIN_REQUEST'
                : HttpKernelInterface::class . '::MASTER_REQUEST'
        );
    }
}
