<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit\UI\Http;

use App\Admin\UI\Http\MissingAdminEntityRedirectSubscriber;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Router\AdminRouteGeneratorInterface;
use EasyCorp\Bundle\EasyAdminBundle\Exception\EntityNotFoundException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class MissingAdminEntityRedirectSubscriberTest extends TestCase
{
    public function testWithoutAResolvableListTheMissingEntityBecomesA404(): void
    {
        $missing = new EntityNotFoundException(['entity_name' => 'App\\Entity', 'entity_id_name' => 'id', 'entity_id_value' => '7']);
        $event = new ExceptionEvent($this->createStub(HttpKernelInterface::class), Request::create('/admin/x/7'), HttpKernelInterface::MAIN_REQUEST, $missing);

        $this->subscriber()->onKernelException($event);

        self::assertNull($event->getResponse());
        self::assertInstanceOf(NotFoundHttpException::class, $event->getThrowable());
        self::assertSame($missing, $event->getThrowable()->getPrevious());
    }

    public function testOtherExceptionsAreLeftAlone(): void
    {
        $other = new \RuntimeException('boom');
        $event = new ExceptionEvent($this->createStub(HttpKernelInterface::class), Request::create('/admin'), HttpKernelInterface::MAIN_REQUEST, $other);

        $this->subscriber()->onKernelException($event);

        self::assertSame($other, $event->getThrowable());
        self::assertNull($event->getResponse());
    }

    private function subscriber(): MissingAdminEntityRedirectSubscriber
    {
        return new MissingAdminEntityRedirectSubscriber(
            $this->createStub(AdminRouteGeneratorInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
        );
    }
}
