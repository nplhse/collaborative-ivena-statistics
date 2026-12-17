<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit\UI\Http\Controller\Page;

use App\Admin\UI\Http\Controller\Page\ContentIconController;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\UX\Icons\Exception\IconNotFoundException;
use Symfony\UX\Icons\IconRendererInterface;

/**
 * The SVG behind the preview of the content icon select (#2569).
 */
#[CoversClass(ContentIconController::class)]
final class ContentIconControllerTest extends TestCase
{
    public function testAnInstalledIconIsServedAsAPrivatelyCachedSvg(): void
    {
        $response = $this->controller()('tabler:compass');

        self::assertSame('<svg xmlns="http://www.w3.org/2000/svg"></svg>', $response->getContent());
        self::assertSame('image/svg+xml', $response->headers->get('Content-Type'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
        self::assertSame('86400', $response->headers->getCacheControlDirective('max-age'));
    }

    public function testAMissingIconIsNotFound(): void
    {
        $this->expectException(NotFoundHttpException::class);

        $this->controller()('tabler:missing');
    }

    private function controller(): ContentIconController
    {
        $iconRenderer = self::createStub(IconRendererInterface::class);
        $iconRenderer->method('renderIcon')->willReturnCallback(
            static fn (string $name, array $attributes): string => 'tabler:missing' === $name
                ? throw new IconNotFoundException($name) : \sprintf('<svg xmlns="%s"></svg>', (string) $attributes['xmlns']),
        );

        return new ContentIconController($iconRenderer);
    }
}
