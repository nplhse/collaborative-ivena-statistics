<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Session;

use App\Shared\Infrastructure\Session\LazyFrameSessionReleaseListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class LazyFrameSessionReleaseListenerTest extends TestCase
{
    public function testAFrameRequestReleasesTheSession(): void
    {
        $session = $this->startedSession();

        $this->dispatch($this->request($session));

        self::assertFalse($session->isStarted());
    }

    public function testAWriteAfterTheReleaseOpensTheSessionAgainAndKeepsTheValue(): void
    {
        $session = $this->startedSession();
        $session->set('before', 'kept');

        $this->dispatch($this->request($session));
        $session->set('after', 'written');

        self::assertTrue($session->isStarted());
        self::assertSame('kept', $session->get('before'));
        self::assertSame('written', $session->get('after'));
    }

    /**
     * @return iterable<string, array{string, bool, int}>
     */
    public static function requestsThatKeepTheSession(): iterable
    {
        yield 'page without frame header' => [Request::METHOD_GET, false, HttpKernelInterface::MAIN_REQUEST];
        yield 'frame sent with POST' => [Request::METHOD_POST, true, HttpKernelInterface::MAIN_REQUEST];
        yield 'frame as sub-request' => [Request::METHOD_GET, true, HttpKernelInterface::SUB_REQUEST];
    }

    #[DataProvider('requestsThatKeepTheSession')]
    public function testOtherRequestsKeepTheSession(string $method, bool $frameHeader, int $requestType): void
    {
        $session = $this->startedSession();

        $this->dispatch($this->request($session, $method, $frameHeader), $requestType);

        self::assertTrue($session->isStarted());
    }

    public function testAFrameRequestWithoutStartedSessionStartsNone(): void
    {
        $session = new Session(new MockArraySessionStorage());

        $this->dispatch($this->request($session));

        self::assertFalse($session->isStarted());
    }

    private function startedSession(): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $session->start();

        return $session;
    }

    private function request(Session $session, string $method = Request::METHOD_GET, bool $frameHeader = true): Request
    {
        $request = Request::create('/frame', $method);
        $request->setSession($session);
        if ($frameHeader) {
            $request->headers->set('Turbo-Frame', 'some-frame');
        }

        return $request;
    }

    private function dispatch(Request $request, int $requestType = HttpKernelInterface::MAIN_REQUEST): void
    {
        $event = new ControllerEvent($this->createStub(HttpKernelInterface::class), static fn (): null => null, $request, $requestType);

        new LazyFrameSessionReleaseListener()->onKernelController($event);
    }
}
