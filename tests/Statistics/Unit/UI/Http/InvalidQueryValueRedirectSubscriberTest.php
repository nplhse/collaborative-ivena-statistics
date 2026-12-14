<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\UI\Http;

use App\Statistics\UI\Http\InvalidQueryValueRedirectSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class InvalidQueryValueRedirectSubscriberTest extends TestCase
{
    public function testRedirectsAStatisticsPageWithoutItsArrayValues(): void
    {
        $event = $this->event(Request::create('/statistics/?period[]=x&scope=public'), new BadRequestHttpException('', new BadRequestException()));

        new InvalidQueryValueRedirectSubscriber()->onKernelException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/statistics/?scope=public', $response->getTargetUrl());
    }

    public function testRedirectsToThePathWhenNoValueRemains(): void
    {
        $event = $this->event(Request::create('/statistics/?period[]=x'), new BadRequestException());

        new InvalidQueryValueRedirectSubscriber()->onKernelException($event);

        $response = $event->getResponse();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame('/statistics/', $response->getTargetUrl());
    }

    /**
     * @return iterable<string, array{Request, \Throwable, int}>
     */
    public static function untouchedRequests(): iterable
    {
        yield 'only text values' => [Request::create('/statistics/?period=x'), new BadRequestException(), HttpKernelInterface::MAIN_REQUEST];
        yield 'other page' => [Request::create('/admin/?period[]=x'), new BadRequestException(), HttpKernelInterface::MAIN_REQUEST];
        yield 'post' => [Request::create('/statistics/?period[]=x', Request::METHOD_POST), new BadRequestException(), HttpKernelInterface::MAIN_REQUEST];
        yield 'other error' => [Request::create('/statistics/?period[]=x'), new \RuntimeException(), HttpKernelInterface::MAIN_REQUEST];
        yield 'sub request' => [Request::create('/statistics/?period[]=x'), new BadRequestException(), HttpKernelInterface::SUB_REQUEST];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('untouchedRequests')]
    public function testLeavesOtherRequestsAlone(Request $request, \Throwable $throwable, int $type): void
    {
        $event = $this->event($request, $throwable, $type);

        new InvalidQueryValueRedirectSubscriber()->onKernelException($event);

        self::assertNull($event->getResponse());
    }

    private function event(Request $request, \Throwable $throwable, int $type = HttpKernelInterface::MAIN_REQUEST): ExceptionEvent
    {
        return new ExceptionEvent($this->createStub(HttpKernelInterface::class), $request, $type, $throwable);
    }
}
