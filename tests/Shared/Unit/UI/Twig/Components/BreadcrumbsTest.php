<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Twig\Components;

use App\Shared\UI\Twig\Components\Breadcrumbs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class BreadcrumbsTest extends TestCase
{
    public function testTheFirstItemLinksToTheHomePage(): void
    {
        $component = new Breadcrumbs($this->urlGenerator());

        $items = $component->getFullItems();

        self::assertSame('link.home', $items[0]['label']);
        self::assertSame('/route/app_default', $items[0]['path'] ?? null);
    }

    public function testSitemapTitleIsTranslatedFromSharedDomain(): void
    {
        $component = new Breadcrumbs($this->urlGenerator());
        $component->items = [
            ['label' => 'sitemap.title'],
        ];

        $items = $component->getFullItems();

        self::assertCount(2, $items);
        self::assertSame('sitemap.title', $items[1]['label']);
        self::assertSame('shared', $items[1]['label_domain']);
        self::assertNotSame(false, $items[1]['translatable'] ?? true);
    }

    #[DataProvider('catalogListTitleProvider')]
    public function testCatalogListTitlesResolveToAllocationDomain(string $label): void
    {
        $component = new Breadcrumbs($this->urlGenerator());
        $component->items = [
            ['label' => $label],
        ];

        $items = $component->getFullItems();

        self::assertSame('allocation', $items[1]['label_domain']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function catalogListTitleProvider(): iterable
    {
        yield 'specialities' => ['title.speciality.list'];
        yield 'assignments' => ['title.assignment.list'];
        yield 'occasions' => ['title.occasion.list'];
        yield 'departments' => ['title.department.list'];
        yield 'dispatch areas' => ['title.dispatch_area.list'];
    }

    public function testExplicitDomainMarksAnUnlistedPrefixAsTranslationKey(): void
    {
        // #1086: "encounter." is not a known prefix, so the label used to be printed raw despite its domain.
        $component = new Breadcrumbs($this->urlGenerator());
        $component->items = [
            ['label' => 'encounter.review.title', 'label_domain' => 'encounter'],
        ];

        $items = $component->getFullItems();

        self::assertSame('encounter', $items[1]['label_domain']);
        self::assertNotSame(false, $items[1]['translatable'] ?? true);
    }

    public function testLabelWithoutDomainOrKnownPrefixStaysPlainText(): void
    {
        $component = new Breadcrumbs($this->urlGenerator());
        $component->items = [
            ['label' => 'Kiel Klinikum'],
            ['label' => 'encounter.review.title'],
        ];

        $items = $component->getFullItems();

        self::assertFalse($items[1]['translatable'] ?? true);
        self::assertFalse($items[2]['translatable'] ?? true, 'without a domain an unknown prefix is still not guessed');
    }

    public function testExplicitTranslatableFalseWinsOverADomain(): void
    {
        $component = new Breadcrumbs($this->urlGenerator());
        $component->items = [
            ['label' => 'St. Marien', 'label_domain' => 'allocation', 'translatable' => false],
        ];

        $items = $component->getFullItems();

        self::assertFalse($items[1]['translatable']);
    }

    private function urlGenerator(): UrlGeneratorInterface
    {
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(static fn (string $name): string => '/route/'.$name);

        return $urlGenerator;
    }
}
