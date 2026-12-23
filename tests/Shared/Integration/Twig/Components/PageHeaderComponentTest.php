<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class PageHeaderComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    public function testRendersTitlePretitleAndSlots(): void
    {
        $html = (string) $this->renderTwigComponent(
            'PageHeader',
            [
                'title' => 'Case flow',
                'pretitle' => 'Analysis',
                'titleTestId' => 'stats-case-flow-heading-title',
                'pretitleTestId' => 'stats-case-flow-heading-subtitle',
            ],
            null,
            [
                'breadcrumbs' => '<nav data-testid="page-header-breadcrumbs">Home</nav>',
                'meta' => '<span data-testid="page-header-meta">Quality</span>',
                'context' => '<p data-testid="page-header-context">Description</p>',
                'actions' => '<button type="button" data-testid="page-header-action">Edit</button>',
            ],
        );

        self::assertStringContainsString('container-xl', $html);
        self::assertStringContainsString('page-header d-print-none', $html);
        self::assertStringContainsString('page-pretitle', $html);
        self::assertStringContainsString('data-testid="stats-case-flow-heading-subtitle"', $html);
        self::assertStringContainsString('Analysis', $html);
        self::assertStringContainsString('page-title mb-0', $html);
        self::assertStringContainsString('data-testid="stats-case-flow-heading-title"', $html);
        self::assertStringContainsString('Case flow', $html);
        self::assertStringContainsString('data-testid="page-header-breadcrumbs"', $html);
        self::assertStringContainsString('flex-shrink-0 d-print-none mt-2', $html);
        self::assertStringContainsString('data-testid="page-header-meta"', $html);
        self::assertStringContainsString('data-testid="page-header-context"', $html);
        self::assertStringContainsString('col-auto ms-auto d-print-none', $html);
        self::assertStringContainsString('btn-list', $html);
        self::assertStringContainsString('data-testid="page-header-action"', $html);
    }

    public function testRendersTheDescriptionBelowTheTitleAndBeforeTheContext(): void
    {
        $html = (string) $this->renderTwigComponent(
            'PageHeader',
            ['title' => 'Data catalog', 'description' => 'Every stored field.'],
            null,
            ['context' => '<span>12 variables</span>'],
        );

        $heading = new Crawler($html)->filter('.page-header__heading');
        self::assertSame('Every stored field.', $heading->filter('[data-testid="page-header-description"]')->text());
        self::assertSame(['page-title mb-0', 'page-header__description text-secondary mt-1', 'page-header__context'], $heading->children()->each(static fn (Crawler $node): string => (string) $node->attr('class')));
    }

    /**
     * The context block gets one wrapper (#2425): a badge placed directly in it is not its own child of the heading,
     * which on phones is laid out with `contain: inline-size` and would cut the badge down to a few letters.
     */
    public function testWrapsTheContextBlockSoABadgeIsNotAChildOfTheHeading(): void
    {
        $html = (string) $this->renderTwigComponent(
            'PageHeader',
            ['title' => 'Allocation'],
            null,
            ['context' => '<span class="badge" data-testid="page-header-badge">Open proposal</span> <span>To review</span>'],
        );

        $heading = new Crawler($html)->filter('.page-header__heading');
        self::assertSame(['page-title mb-0', 'page-header__context'], $heading->children()->each(static fn (Crawler $child): string => (string) $child->attr('class')));
        self::assertCount(1, $heading->filter('.page-header__context > [data-testid="page-header-badge"]'));
    }

    public function testRendersActionSlotsOnceWithThePrimaryActionLast(): void
    {
        $html = (string) $this->renderTwigComponent(
            'PageHeader',
            [
                'title' => 'Insight',
            ],
            null,
            [
                'actions' => '<button type="button" class="btn" data-testid="primary-action">Filter</button>',
                'secondaryActions' => '<a class="btn" href="/details" data-testid="secondary-link">Details</a>',
                'trailingActions' => '<button type="button" class="btn" data-testid="trailing-action">Scope</button>',
                'primaryActions' => '<a class="btn btn-primary" href="/new" data-testid="main-action">New</a>',
            ],
        );

        foreach (['primary-action', 'secondary-link', 'trailing-action', 'main-action'] as $testId) {
            self::assertSame(1, substr_count($html, 'data-testid="'.$testId.'"'), $testId.' is rendered once.');
        }

        self::assertStringContainsString('data-testid="page-header-more-toggle"', $html);
        self::assertStringContainsString('data-bs-toggle="dropdown"', $html);
        self::assertStringContainsString('aria-expanded="false"', $html);
        self::assertStringContainsString('title="More"', $html);
        self::assertStringContainsString('<span class="page-header__more-label">More</span>', $html);

        $positions = [];
        foreach (['primary-action', 'page-header-more-menu', 'secondary-link', 'trailing-action', 'main-action'] as $testId) {
            $position = strpos($html, 'data-testid="'.$testId.'"');
            self::assertNotFalse($position, $testId);
            $positions[] = $position;
        }

        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions, 'Leading action, More menu with the secondary actions, trailing action, primary action last.');
    }

    public function testUtilityActionsFollowTheSecondaryActionsInTheirOwnMenuGroup(): void
    {
        $html = (string) $this->renderTwigComponent(
            'PageHeader',
            [
                'title' => 'Insight',
            ],
            null,
            [
                'secondaryActions' => '<a class="btn" href="/details" data-testid="secondary-link">Details</a>',
                'utilityActions' => '<a class="btn btn-icon" href="/help" aria-label="Help" data-testid="help">?</a>',
            ],
        );

        self::assertMatchesRegularExpression(
            '/data-testid="page-header-more-secondary".*data-testid="secondary-link".*data-testid="page-header-more-utilities".*data-testid="help"/s',
            $html,
        );
        self::assertStringContainsString('btn-group page-header__more-group page-header__more-group--utility', $html);
    }

    public function testUtilityActionsAloneStillGetTheMoreMenu(): void
    {
        $html = (string) $this->renderTwigComponent(
            'PageHeader',
            [
                'title' => 'Imports',
            ],
            null,
            [
                'utilityActions' => '<a class="btn btn-icon" href="/help" aria-label="Help" data-testid="help">?</a>',
            ],
        );

        self::assertStringContainsString('data-testid="page-header-more-toggle"', $html);
        self::assertStringContainsString('data-testid="page-header-more-utilities"', $html);
        self::assertStringNotContainsString('data-testid="page-header-more-secondary"', $html);
    }

    public function testOmitsMoreMenuWithoutSecondaryActions(): void
    {
        $html = (string) $this->renderTwigComponent(
            'PageHeader',
            [
                'title' => 'List',
            ],
            null,
            [
                'actions' => '<button type="button" class="btn">Filter</button>',
            ],
        );

        self::assertStringContainsString('btn-list', $html);
        self::assertStringNotContainsString('page-header-more', $html);
    }

    public function testOmitsBreadcrumbRowAndActionsWhenEmpty(): void
    {
        $html = (string) $this->renderTwigComponent('PageHeader', [
            'title' => 'Only title',
        ]);

        self::assertStringContainsString('Only title', $html);
        self::assertStringNotContainsString('d-flex align-items-start', $html);
        self::assertStringNotContainsString('btn-list', $html);
        self::assertStringNotContainsString('page-header__actions', $html);
        self::assertStringNotContainsString('page-pretitle', $html);
    }

    public function testWritesTheTitleAsTheOnlyH1(): void
    {
        $crawler = $this->renderTwigComponent('PageHeader', ['title' => 'Imports & more', 'titleTestId' => 'heading'])->crawler();

        self::assertCount(1, $crawler->filter('h1'));
        self::assertSame('Imports & more', $crawler->filter('h1.page-title[data-testid="heading"]')->text());
        self::assertCount(0, $crawler->filter('h2'));
    }

    public function testTheTitleBlockIsTheContentOfTheH1(): void
    {
        $crawler = $this->renderTwigComponent(
            'PageHeader',
            ['title' => 'Ignored', 'titleTestId' => 'heading'],
            null,
            ['title' => 'Kept <span data-testid="lock">lock</span>'],
        )->crawler();

        self::assertSame('Kept lock', $crawler->filter('h1.page-title[data-testid="heading"]')->text());
        self::assertCount(1, $crawler->filter('h1 [data-testid="lock"]'));
    }

    public function testUsesCustomActionsClass(): void
    {
        $html = (string) $this->renderTwigComponent(
            'PageHeader',
            [
                'title' => 'Explorer',
                'actionsClass' => 'd-flex flex-wrap align-items-center justify-content-end gap-2',
                'actionsTestId' => 'stats-analysis-explorer-actions',
                'class' => 'mb-0',
            ],
            null,
            [
                'actions' => '<button type="button">Save</button>',
            ],
        );

        self::assertStringContainsString('page-header d-print-none mb-0', $html);
        self::assertStringContainsString('data-testid="stats-analysis-explorer-actions"', $html);
        self::assertStringContainsString('d-flex flex-wrap align-items-center justify-content-end gap-2', $html);
        self::assertStringNotContainsString('btn-list', $html);
    }

    public function testThePrimaryActionJoinsTheToolsWhenNoContextActionSitsBetween(): void
    {
        // #954: phones keep filter, "More" and the primary action together next to a short title.
        $crawler = $this->renderTwigComponent('PageHeader', ['title' => 'Imports'], null, [
            'actions' => '<button type="button" class="btn" data-testid="filter">Filter</button>',
            'primaryActions' => '<a class="btn btn-primary" href="/new" data-testid="new">New</a>',
        ])->crawler();

        $tools = $crawler->filter('.page-header__tools');
        self::assertCount(1, $tools);
        self::assertCount(1, $tools->filter('[data-testid="filter"]'));
        self::assertCount(1, $tools->filter('.page-header__primary [data-testid="new"]'));
    }

    public function testContextActionsSeparateTheToolsFromThePrimaryAction(): void
    {
        $crawler = $this->renderTwigComponent('PageHeader', ['title' => 'Hospitals'], null, [
            'actions' => '<button type="button" class="btn" data-testid="filter">Filter</button>',
            'trailingActions' => '<div data-testid="scope">Scope</div>',
            'primaryActions' => '<a class="btn btn-primary" href="/new" data-testid="new">New</a>',
        ])->crawler();

        self::assertCount(0, $crawler->filter('.page-header__tools [data-testid="new"]'));
        $order = $crawler->filter('.page-header__actions > div > *')->each(
            static fn ($node): string => (string) ($node->attr('data-testid') ?? $node->attr('class')),
        );
        self::assertSame('scope', $order[1]);
        self::assertStringContainsString('page-header__tools', $order[0]);
        self::assertStringContainsString('page-header__primary', $order[2]);
    }
}
