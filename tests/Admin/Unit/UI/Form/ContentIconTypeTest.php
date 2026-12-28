<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit\UI\Form;

use App\Admin\UI\Form\ContentIconType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\FormView;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\UX\Icons\Exception\IconNotFoundException;
use Symfony\UX\Icons\IconRendererInterface;

/**
 * The icon select of page content (#2569): options from the catalog, a stored icon outside of it stays the selected
 * value, and the preview is only offered for installed icons.
 */
#[CoversClass(ContentIconType::class)]
final class ContentIconTypeTest extends TestCase
{
    public function testTheOptionsAreTheCatalogGroupedByCategory(): void
    {
        $view = $this->view('tabler:building-hospital');

        self::assertIsArray($view->vars['icon_groups']);
        self::assertArrayHasKey('medical', $view->vars['icon_groups']);
        self::assertContains(
            ['value' => 'tabler:building-hospital', 'name' => 'building-hospital', 'preview' => '/icons/tabler:building-hospital'],
            $view->vars['icon_groups']['medical'],
        );
        self::assertFalse($view->vars['current_outside_catalog']);
        self::assertSame('/icons/tabler:building-hospital', $view->vars['current_preview']);
    }

    public function testAnInstalledIconOutsideTheCatalogKeepsItsPreview(): void
    {
        $view = $this->view('tabler:arrow-left');

        self::assertTrue($view->vars['current_outside_catalog']);
        self::assertSame('/icons/tabler:arrow-left', $view->vars['current_preview']);
    }

    public function testAMissingIconHasNoPreview(): void
    {
        $view = $this->view('tabler:missing');

        self::assertTrue($view->vars['current_outside_catalog']);
        self::assertNull($view->vars['current_preview']);
    }

    public function testNoIconHasNoPreview(): void
    {
        $view = $this->view(null);

        self::assertFalse($view->vars['current_outside_catalog']);
        self::assertNull($view->vars['current_preview']);
    }

    public function testTheSubmittedValueIsTheIconName(): void
    {
        $form = $this->formFactory()->create(ContentIconType::class);

        $form->submit('tabler:arrow-left');

        self::assertSame('tabler:arrow-left', $form->getData());
    }

    private function view(?string $value): FormView
    {
        return $this->formFactory()->create(ContentIconType::class, $value)->createView();
    }

    private function formFactory(): FormFactoryInterface
    {
        $urlGenerator = self::createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $route, array $parameters): string => '/icons/'.(string) $parameters['icon'],
        );

        $iconRenderer = self::createStub(IconRendererInterface::class);
        $iconRenderer->method('renderIcon')->willReturnCallback(
            static fn (string $name): string => 'tabler:missing' === $name ? throw new IconNotFoundException($name) : '<svg></svg>',
        );

        return Forms::createFormFactoryBuilder()
            ->addExtension(new PreloadedExtension([new ContentIconType($urlGenerator, $iconRenderer)], []))
            ->getFormFactory();
    }
}
