<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Twig\Components;

use App\Shared\Application\DataCoverage\CoverageState;
use App\Shared\UI\Twig\Components\CoverageMonthGrid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CoverageMonthGrid::class)]
final class CoverageMonthGridTest extends TestCase
{
    public function testShadesAreRelativeToTheBusiestMonth(): void
    {
        // Steps of 25 of 100: 1 to 25 is level 1, 26 to 50 is level 2.
        self::assertSame([4, 2, 1, 1], $this->levels([
            [CoverageState::Covered, 100],
            [CoverageState::Covered, 26],
            [CoverageState::Partial, 25],
            [CoverageState::Covered, 0],
        ]));
    }

    public function testOnlyMonthsWithDataAreShaded(): void
    {
        self::assertSame([4, null, null], $this->levels([
            [CoverageState::Covered, 10],
            [CoverageState::Gap, 0],
            [CoverageState::InProgress, 8],
        ]));
    }

    public function testWithoutCountsAllCoveredMonthsHaveTheSameTone(): void
    {
        self::assertSame([3, 3, null], $this->levels([
            [CoverageState::Covered, null],
            [CoverageState::Partial, null],
            [CoverageState::Gap, null],
        ]));
    }

    public function testAYearWithoutAnyMonthKeepsItsRow(): void
    {
        $grid = new CoverageMonthGrid();
        $grid->months = [$this->month('2023-05', CoverageState::Covered, 1), $this->month('2025-02', CoverageState::Covered, 1)];

        self::assertSame([2023 => [5], 2024 => [], 2025 => [2]], array_map(array_keys(...), $grid->getYears()));
    }

    /**
     * @param list<array{CoverageState, int|null}> $cells
     *
     * @return list<int|null>
     */
    private function levels(array $cells): array
    {
        $grid = new CoverageMonthGrid();
        foreach ($cells as $index => [$state, $count]) {
            $grid->months[] = $this->month('2026-'.($index + 1), $state, $count);
        }

        return array_column($grid->getYears()[2026], 'level');
    }

    /**
     * @return array{month: \DateTimeImmutable, state: CoverageState, description: string, count: int|null}
     */
    private function month(string $month, CoverageState $state, ?int $count): array
    {
        return ['month' => new \DateTimeImmutable($month.'-1'), 'state' => $state, 'description' => '', 'count' => $count];
    }
}
