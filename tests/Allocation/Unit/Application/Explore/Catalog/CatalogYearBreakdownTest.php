<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Explore\Catalog;

use App\Allocation\Application\Explore\Catalog\CatalogYearBreakdown;
use PHPUnit\Framework\TestCase;

/**
 * Hospitals 1, 2 and 3; a year passes CatalogPrivacyPolicy with at least 10 allocations from 3 hospitals.
 */
final class CatalogYearBreakdownTest extends TestCase
{
    public function testYearsThatPassAreShownInOrder(): void
    {
        $years = CatalogYearBreakdown::fromRows([
            ...$this->year(2025, [1 => 4, 2 => 4, 3 => 4]),
            ...$this->year(2024, [1 => 4, 2 => 3, 3 => 3]),
        ]);

        self::assertSame([
            ['year' => 2024, 'count' => 10, 'hidden' => false],
            ['year' => 2025, 'count' => 12, 'hidden' => false],
        ], $years);
    }

    public function testAYearThatFailsAloneHidesTheSmallestShownYearToo(): void
    {
        // 2023 (4 at one hospital) fails; 2023 could be worked out from the total, so the smallest shown year, 2024
        // (10), is hidden as well. 2023 and 2024 together (14 at 3 hospitals, hospital 1 with 7 = 50 %) pass, so 2025
        // stays.
        $years = CatalogYearBreakdown::fromRows([
            ...$this->year(2023, [1 => 4]),
            ...$this->year(2024, [1 => 3, 2 => 4, 3 => 3]),
            ...$this->year(2025, [1 => 6, 2 => 6, 3 => 6]),
        ]);

        self::assertSame([
            ['year' => 2023, 'count' => 4, 'hidden' => true],
            ['year' => 2024, 'count' => 10, 'hidden' => true],
            ['year' => 2025, 'count' => 18, 'hidden' => false],
        ], $years);
    }

    public function testHiddenYearsThatPassTogetherHideNothingElse(): void
    {
        // 2023 (hospital 1) and 2024 (hospitals 2 and 3) each fail, together they hold 10 at 3 hospitals.
        $years = CatalogYearBreakdown::fromRows([
            ...$this->year(2023, [1 => 4]),
            ...$this->year(2024, [2 => 3, 3 => 3]),
            ...$this->year(2025, [1 => 4, 2 => 4, 3 => 4]),
        ]);

        self::assertSame([true, true, false], array_column($years, 'hidden'));
    }

    public function testWhenEveryYearFailsAllAreHidden(): void
    {
        $years = CatalogYearBreakdown::fromRows([...$this->year(2024, [1 => 2]), ...$this->year(2025, [1 => 2])]);

        self::assertSame([true, true], array_column($years, 'hidden'));
    }

    public function testWithoutSuppressionEveryYearIsShown(): void
    {
        $years = CatalogYearBreakdown::withoutSuppression([...$this->year(2025, [1 => 2]), ...$this->year(2024, [1 => 1, 2 => 1])]);

        self::assertSame([
            ['year' => 2024, 'count' => 2, 'hidden' => false],
            ['year' => 2025, 'count' => 2, 'hidden' => false],
        ], $years);
    }

    public function testNoRowsGiveNoYears(): void
    {
        self::assertSame([], CatalogYearBreakdown::fromRows([]));
    }

    /**
     * @param array<int, int> $countsByHospital
     *
     * @return list<array{year: int, hospital_id: int, count: int}>
     */
    private function year(int $year, array $countsByHospital): array
    {
        $rows = [];
        foreach ($countsByHospital as $hospitalId => $count) {
            $rows[] = ['year' => $year, 'hospital_id' => $hospitalId, 'count' => $count];
        }

        return $rows;
    }
}
