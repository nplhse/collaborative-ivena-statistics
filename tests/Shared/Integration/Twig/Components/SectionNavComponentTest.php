<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class SectionNavComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    /**
     * @return list<array<string, mixed>>
     */
    private function threeTabs(): array
    {
        return [
            ['label' => 'Overview', 'url' => '/a', 'testId' => 'tab-a'],
            ['label' => 'Duration', 'url' => '/b', 'active' => true, 'testId' => 'tab-b', 'attr' => ['data-turbo-frame' => 'frame']],
            ['label' => 'Groups', 'url' => '/c', 'testId' => 'tab-c'],
        ];
    }

    public function testTabsFromTheBreakpointAndADropdownNamingTheActiveEntryBelowIt(): void
    {
        $crawler = $this->renderTwigComponent('SectionNav', [
            'items' => $this->threeTabs(),
            'label' => 'Sections',
            'testId' => 'nav',
        ])->crawler();

        $nav = $crawler->filter('nav[data-testid="nav"]');
        self::assertSame('Sections', $nav->attr('aria-label'));

        $tabs = $nav->filter('ul.nav-tabs .nav-link');
        self::assertCount(3, $tabs);
        self::assertStringContainsString('d-none d-md-block', (string) $nav->filter('ul.nav-tabs')->ancestors()->first()->attr('class'));
        self::assertSame('page', $nav->filter('[data-testid="tab-b"]')->attr('aria-current'));
        self::assertSame('frame', $nav->filter('[data-testid="tab-b"]')->attr('data-turbo-frame'));

        $dropdown = $nav->filter('.section-nav__dropdown');
        self::assertStringContainsString('d-md-none', (string) $dropdown->attr('class'));
        self::assertSame('Duration', trim($dropdown->filter('.section-nav__current')->text()));
        self::assertSame('Sections:', trim($dropdown->filter('.section-nav__toggle .visually-hidden')->text()));

        $entries = $dropdown->filter('.dropdown-item');
        self::assertCount(3, $entries);
        self::assertSame(['/a', '/b', '/c'], $entries->each(static fn ($a): ?string => $a->attr('href')));
        self::assertSame('page', $entries->eq(1)->attr('aria-current'));
        self::assertSame('frame', $entries->eq(1)->attr('data-turbo-frame'));
        // Test ids stay on the tabs so that selectors keep matching one element.
        self::assertCount(0, $dropdown->filter('[data-testid]'));
    }

    public function testFewerThanThreeEntriesStayTabsAtEveryWidth(): void
    {
        $crawler = $this->renderTwigComponent('SectionNav', [
            'items' => \array_slice($this->threeTabs(), 0, 2),
            'label' => 'Sections',
        ])->crawler();

        self::assertCount(0, $crawler->filter('.section-nav__dropdown'));
        self::assertStringNotContainsString('d-none', (string) $crawler->filter('ul.nav-tabs')->ancestors()->first()->attr('class'));
    }

    public function testTheListVariantRendersGroupsAndACaptionAboveTheDropdown(): void
    {
        $crawler = $this->renderTwigComponent('SectionNav', [
            'variant' => 'list',
            'breakpoint' => 'lg',
            'card' => true,
            'label' => 'Edit hospital',
            'caption' => 'Edit hospital',
            'items' => [
                ['label' => 'General', 'url' => '/g', 'group' => 'Edit hospital'],
                ['label' => 'Address', 'url' => '/ad', 'active' => true, 'group' => 'Edit hospital'],
                ['label' => 'Grants', 'url' => '/gr', 'group' => 'Manage access', 'badge' => 4, 'badgeTestId' => 'grants-count'],
            ],
        ])->crawler();

        self::assertSame(['Edit hospital', 'Manage access'], $crawler->filter('.card .subheader')->each(static fn ($n): string => trim($n->text())));
        self::assertCount(3, $crawler->filter('.card .list-group-item'));
        self::assertSame('4', trim($crawler->filter('[data-testid="grants-count"]')->text()));

        $dropdown = $crawler->filter('.section-nav__dropdown');
        self::assertStringContainsString('d-lg-none', (string) $dropdown->attr('class'));
        self::assertSame('Edit hospital', trim($dropdown->filter('.subheader')->text()));
        // The first group repeats the caption, so only the second group gets a header in the menu.
        self::assertSame(['Manage access'], $dropdown->filter('.dropdown-header')->each(static fn ($n): string => trim($n->text())));
        self::assertSame('Address', trim($dropdown->filter('.section-nav__current')->text()));
    }

    public function testWithoutAnActiveEntryTheDropdownButtonShowsTheLabel(): void
    {
        $items = array_map(static function (array $item): array {
            unset($item['active']);

            return $item;
        }, $this->threeTabs());

        $crawler = $this->renderTwigComponent('SectionNav', ['items' => $items, 'label' => 'Sections'])->crawler();

        self::assertSame('Sections', trim($crawler->filter('.section-nav__current')->text()));
        self::assertCount(0, $crawler->filter('[aria-current="page"]'));
    }
}
