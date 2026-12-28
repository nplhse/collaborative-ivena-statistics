<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use App\Shared\Application\DataCoverage\CoverageState;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class CoverageMonthGridComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    public function testMonthsStandInTheirYearAndCarryTheirTextForScreenReaders(): void
    {
        $grid = $this->grid([
            ['month' => new \DateTimeImmutable('2025-12-01'), 'state' => CoverageState::Covered, 'description' => 'complete'],
            ['month' => new \DateTimeImmutable('2026-01-01'), 'state' => CoverageState::Gap, 'description' => 'possible gap'],
        ]);

        self::assertSame(['2025', '2026'], $grid->filter('[data-year]')->each(static fn (Crawler $row): string => (string) $row->attr('data-year')));
        self::assertSame('2025-12', $grid->filter('[data-year="2025"] [data-month]')->attr('data-month'));
        self::assertCount(11, $grid->filter('[data-year="2025"] .coverage-grid-empty'));
        self::assertSame('January 2026: possible gap', trim($grid->filter('[data-month="2026-01"] .visually-hidden')->text()));
    }

    /** @param list<array<string, mixed>> $months */
    private function grid(array $months): Crawler
    {
        return new Crawler((string) $this->renderTwigComponent('CoverageMonthGrid', ['label' => 'Coverage', 'months' => $months]));
    }
}
