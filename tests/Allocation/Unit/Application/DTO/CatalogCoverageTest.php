<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\DTO;

use App\Allocation\Application\DTO\CatalogCoverage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CatalogCoverageTest extends TestCase
{
    #[DataProvider('coverageWithoutSharePercentProvider')]
    public function testSharePercentIsNull(CatalogCoverage $coverage): void
    {
        $share = $coverage->sharePercent();

        self::assertNull($share);
    }

    public function testSharePercentRoundsToTwoDecimals(): void
    {
        $coverage = new CatalogCoverage(1, 3, 1, 1, 1, null, null, [], false);

        $share = $coverage->sharePercent();

        self::assertEqualsWithDelta(33.333, $share, 0.001);
    }

    public function testEmptyFactory(): void
    {
        $coverage = CatalogCoverage::empty();

        $hasData = $coverage->hasData();

        self::assertFalse($hasData);
        self::assertSame(0, $coverage->allocationCount);
        self::assertFalse($coverage->suppressed);
    }

    public function testHasDataWhenRestrictedCoverageKeepsPeriodWithoutVolume(): void
    {
        $coverage = new CatalogCoverage(
            allocationCount: 0,
            totalAllocationCount: 0,
            hospitalCount: 0,
            dispatchAreaCount: 0,
            stateCount: 0,
            firstAt: new \DateTimeImmutable('2024-01-01'),
            lastAt: new \DateTimeImmutable('2024-06-01'),
            years: [['year' => 2024, 'count' => 1]],
            suppressed: false,
            revealSensitiveMetrics: false,
        );

        $hasData = $coverage->hasData();

        self::assertTrue($hasData);
    }

    public function testAHiddenYearShowsItsPresenceButNotItsCountAndDoesNotSetTheScale(): void
    {
        // #1860: 2023 is hidden (3 of one hospital); 2024 with 40 is the peak of the shown years.
        $coverage = new CatalogCoverage(70, 100, 3, 1, 1, null, null, [
            ['year' => 2023, 'count' => 3, 'hidden' => true],
            ['year' => 2024, 'count' => 40, 'hidden' => false],
            ['year' => 2025, 'count' => 27, 'hidden' => false],
        ], false, currentYear: 2025);

        $cells = array_merge(...$coverage->yearHeatmap(2023, 3));

        self::assertSame([0, true, 0.55], [$cells[0]['count'], $cells[0]['countHidden'], $cells[0]['intensity']]);
        self::assertSame([40, false, 1.0], [$cells[1]['count'], $cells[1]['countHidden'], $cells[1]['intensity']]);
        self::assertSame(0.675, $cells[2]['intensity']);
    }

    /**
     * #1873: only the shown years set the scale. 2019 lies before the grid and 2025 after the current year 2024;
     * their counts of 100 and 80 must not make 2024 (10, the only shown count) look pale.
     */
    public function testYearsOutsideTheGridDoNotSetTheScale(): void
    {
        $coverage = new CatalogCoverage(190, 190, 3, 1, 1, null, null, [
            ['year' => 2019, 'count' => 100],
            ['year' => 2024, 'count' => 10],
            ['year' => 2025, 'count' => 80],
        ], false, currentYear: 2024);

        $cells = array_column(array_merge(...$coverage->yearHeatmap(2020, 5)), null, 'year');

        self::assertSame(1.0, $cells[2024]['intensity']);
        self::assertSame([true, 0, 0.0], [$cells[2025]['future'], $cells[2025]['count'], $cells[2025]['intensity']]);
        self::assertArrayNotHasKey(2019, $cells);
    }

    public function testAYearHeatmapOfHiddenYearsOnly(): void
    {
        $coverage = new CatalogCoverage(9, 100, 3, 1, 1, null, null, [['year' => 2025, 'count' => 9, 'hidden' => true]], false, currentYear: 2025);

        self::assertTrue($coverage->yearHeatmap(2025, 1)[0][0]['countHidden']);
    }

    public function testYearHeatmapUsesTheCurrentYearOfTheCoverage(): void
    {
        $coverage = new CatalogCoverage(
            allocationCount: 30,
            totalAllocationCount: 100,
            hospitalCount: 2,
            dispatchAreaCount: 1,
            stateCount: 1,
            firstAt: new \DateTimeImmutable('2016-01-01'),
            lastAt: new \DateTimeImmutable('2018-12-31'),
            years: [['year' => 2016, 'count' => 30]],
            suppressed: false,
            currentYear: 2017,
        );

        $rows = $coverage->yearHeatmap();

        self::assertSame(
            [2015 => false, 2016 => false, 2017 => false, 2018 => true, 2019 => true],
            array_column($rows[0], 'future', 'year'),
        );
    }

    public function testYearHeatmapMarksNoFutureYearsWithoutACurrentYear(): void
    {
        $coverage = new CatalogCoverage(
            allocationCount: 30,
            totalAllocationCount: 100,
            hospitalCount: 2,
            dispatchAreaCount: 1,
            stateCount: 1,
            firstAt: new \DateTimeImmutable('2016-01-01'),
            lastAt: new \DateTimeImmutable('2016-12-31'),
            years: [['year' => 2016, 'count' => 30]],
            suppressed: false,
        );

        $rows = $coverage->yearHeatmap();

        self::assertSame(
            [2015 => false, 2016 => false, 2017 => false, 2018 => false, 2019 => false],
            array_column($rows[0], 'future', 'year'),
        );
    }

    public function testYearHeatmapStartsAt2015WithFiveColumns(): void
    {
        $coverage = self::coverageFor2016And2018(revealSensitiveMetrics: true);

        $rows = $coverage->yearHeatmap(currentYear: 2019);

        self::assertSame([[2015, 2016, 2017, 2018, 2019]], [array_column($rows[0], 'year')]);
    }

    /**
     * @param array{year: int, count: int, intensity: float, future: bool, countHidden: bool, hasData: bool} $expectedCell
     */
    #[DataProvider('heatmapCellProvider')]
    public function testYearHeatmapCell(bool $revealSensitiveMetrics, int $column, array $expectedCell): void
    {
        $coverage = self::coverageFor2016And2018($revealSensitiveMetrics);

        $rows = $coverage->yearHeatmap(currentYear: 2019);

        self::assertSame($expectedCell, $rows[0][$column]);
    }

    public function testYearHeatmapPadsTheLastRowToFullColumns(): void
    {
        $coverage = $this->coverageFor2020And2021();

        $rows = $coverage->yearHeatmap(currentYear: 2022);

        self::assertSame(
            [[2015, 2016, 2017, 2018, 2019], [2020, 2021, 2022, 2023, 2024]],
            [array_column($rows[0], 'year'), array_column($rows[1], 'year')],
        );
    }

    public function testYearHeatmapMarksYearsAfterTheCurrentYearAsFuture(): void
    {
        $coverage = $this->coverageFor2020And2021();

        $rows = $coverage->yearHeatmap(currentYear: 2022);

        self::assertSame(
            [2020 => false, 2021 => false, 2022 => false, 2023 => true, 2024 => true],
            array_column($rows[1], 'future', 'year'),
        );
    }

    public function testYearHeatmapDropsTheCountsOfFutureYears(): void
    {
        $coverage = new CatalogCoverage(
            allocationCount: 4,
            totalAllocationCount: 4,
            hospitalCount: 1,
            dispatchAreaCount: 1,
            stateCount: 1,
            firstAt: new \DateTimeImmutable('2024-01-01'),
            lastAt: new \DateTimeImmutable('2025-12-31'),
            years: [
                ['year' => 2024, 'count' => 1],
                ['year' => 2025, 'count' => 3],
            ],
            suppressed: false,
        );

        $rows = $coverage->yearHeatmap(currentYear: 2024);

        self::assertSame(
            [2025 => 0, 2026 => 0, 2027 => 0, 2028 => 0, 2029 => 0],
            array_column($rows[2], 'count', 'year'),
        );
    }

    #[DataProvider('coverageWithoutHeatmapProvider')]
    public function testYearHeatmapIsEmpty(CatalogCoverage $coverage): void
    {
        $rows = $coverage->yearHeatmap();

        self::assertSame([], $rows);
    }

    /**
     * @return iterable<string, array{CatalogCoverage}>
     */
    public static function coverageWithoutSharePercentProvider(): iterable
    {
        yield 'suppressed' => [new CatalogCoverage(3, 100, 0, 0, 0, null, null, [], true)];
        yield 'empty total' => [new CatalogCoverage(10, 0, 1, 1, 1, null, null, [], false)];
        yield 'sensitive metrics restricted' => [self::coverageFor2016And2018(revealSensitiveMetrics: false)];
    }

    /**
     * Fixture: 2016 = 10, 2018 = 20 (peak), current year 2019.
     *
     * @return iterable<string, array{bool, int, array{year: int, count: int, intensity: float, future: bool, countHidden: bool, hasData: bool}}>
     */
    public static function heatmapCellProvider(): iterable
    {
        yield 'revealed year without data' => [true, 0, ['year' => 2015, 'count' => 0, 'intensity' => 0.0, 'future' => false, 'countHidden' => false, 'hasData' => false]];
        yield 'revealed year at half the peak' => [true, 1, ['year' => 2016, 'count' => 10, 'intensity' => 0.5, 'future' => false, 'countHidden' => false, 'hasData' => true]];
        yield 'revealed peak year' => [true, 3, ['year' => 2018, 'count' => 20, 'intensity' => 1.0, 'future' => false, 'countHidden' => false, 'hasData' => true]];
        yield 'revealed current year is not future' => [true, 4, ['year' => 2019, 'count' => 0, 'intensity' => 0.0, 'future' => false, 'countHidden' => false, 'hasData' => false]];
        yield 'restricted year without data' => [false, 0, ['year' => 2015, 'count' => 0, 'intensity' => 0.0, 'future' => false, 'countHidden' => false, 'hasData' => false]];
        yield 'restricted year hides the count' => [false, 1, ['year' => 2016, 'count' => 0, 'intensity' => 0.55, 'future' => false, 'countHidden' => true, 'hasData' => true]];
        yield 'restricted peak year hides the count' => [false, 3, ['year' => 2018, 'count' => 0, 'intensity' => 0.55, 'future' => false, 'countHidden' => true, 'hasData' => true]];
    }

    /**
     * @return iterable<string, array{CatalogCoverage}>
     */
    public static function coverageWithoutHeatmapProvider(): iterable
    {
        yield 'suppressed' => [new CatalogCoverage(
            allocationCount: 2,
            totalAllocationCount: 100,
            hospitalCount: 1,
            dispatchAreaCount: 1,
            stateCount: 1,
            firstAt: null,
            lastAt: null,
            years: [['year' => 2020, 'count' => 2]],
            suppressed: true,
        )];
        yield 'without years' => [CatalogCoverage::empty()];
    }

    private static function coverageFor2016And2018(bool $revealSensitiveMetrics): CatalogCoverage
    {
        return new CatalogCoverage(
            allocationCount: 30,
            totalAllocationCount: 100,
            hospitalCount: 2,
            dispatchAreaCount: 1,
            stateCount: 1,
            firstAt: new \DateTimeImmutable('2016-01-01'),
            lastAt: new \DateTimeImmutable('2018-12-31'),
            years: [
                ['year' => 2016, 'count' => 10],
                ['year' => 2018, 'count' => 20],
            ],
            suppressed: false,
            revealSensitiveMetrics: $revealSensitiveMetrics,
        );
    }

    private function coverageFor2020And2021(): CatalogCoverage
    {
        return new CatalogCoverage(
            allocationCount: 5,
            totalAllocationCount: 5,
            hospitalCount: 1,
            dispatchAreaCount: 1,
            stateCount: 1,
            firstAt: new \DateTimeImmutable('2020-01-01'),
            lastAt: new \DateTimeImmutable('2021-12-31'),
            years: [
                ['year' => 2020, 'count' => 2],
                ['year' => 2021, 'count' => 3],
            ],
            suppressed: false,
        );
    }
}
