<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Http;

use App\Shared\Infrastructure\Http\DatabaseIdRouteListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class DatabaseIdRouteListenerTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>}> */
    public static function outOfRangeIds(): iterable
    {
        yield 'id' => [['id' => '2147483648']];
        yield 'named id' => [['id' => '1', 'hospitalId' => '99999999999']];
        yield 'short name' => [['shortName' => '99999999999']];
    }

    /** @param array<string, mixed> $parameters */
    #[DataProvider('outOfRangeIds')]
    public function testAnIdAboveTheRangeIsNotFound(array $parameters): void
    {
        $this->expectException(NotFoundHttpException::class);

        new DatabaseIdRouteListener()($this->event(['_route_params' => $parameters]));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function otherRequests(): iterable
    {
        yield 'largest id' => [['_route_params' => ['id' => '2147483647']]];
        yield 'uuid' => [['_route_params' => ['publicId' => '0192f0c1-2d3e-7a4b-8c5d-6e7f8091a2b3']]];
        yield 'digits that are no id' => [['_route_params' => ['slug' => '99999999999']]];
        yield 'no route' => [[]];
    }

    /** @param array<string, mixed> $attributes */
    #[DataProvider('otherRequests')]
    public function testOtherRequestsPass(array $attributes): void
    {
        $event = $this->event($attributes);

        new DatabaseIdRouteListener()($event);

        self::assertFalse($event->hasResponse());
    }

    /** @param array<string, mixed> $attributes */
    private function event(array $attributes): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), new Request(attributes: $attributes), HttpKernelInterface::MAIN_REQUEST);
    }
}
