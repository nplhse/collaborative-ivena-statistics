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

    public function testAYearHiddenInAnyCaseJoinsTheHiddenYears(): void
    {
        // 2023 (4 at hospital 1) fails. Alone it would also hide 2024; with 2025 hidden in any case, 2023 and 2025
        // together (22 at 3 hospitals, hospital 1 with 10 = 45 %) pass, so 2024 and 2026 stay.
        $years = CatalogYearBreakdown::fromRows([
            ...$this->year(2023, [1 => 4]),
            ...$this->year(2024, [1 => 3, 2 => 4, 3 => 3]),
            ...$this->year(2025, [1 => 6, 2 => 6, 3 => 6]),
            ...$this->year(2026, [1 => 7, 2 => 7, 3 => 7]),
        ], [2025]);

        self::assertSame([true, false, true, false], array_column($years, 'hidden'));
    }

    public function testAYearHiddenInAnyCaseWithoutAllocationsChangesNothing(): void
    {
        $years = CatalogYearBreakdown::fromRows([...$this->year(2025, [1 => 4, 2 => 4, 3 => 4])], [2030]);

        self::assertSame([['year' => 2025, 'count' => 12, 'hidden' => false]], $years);
    }

    public function testAPageHidesAYearThatTheYearsOfItsMembersWouldGiveAway(): void
    {
        // #2922: the page holds 16 in 2024, member 1 shows 12 of them, member 2 (4) hides its count. 16 - 12 = 4
        // would give member 2 away.
        $givenAway = CatalogYearBreakdown::givenAwayByMembers(
            [2024 => [1 => 6, 2 => 5, 3 => 5]],
            [1 => [2024 => [1 => 4, 2 => 4, 3 => 4]], 2 => [2024 => [1 => 2, 2 => 1, 3 => 1]]],
            [2 => true],
        );

        self::assertSame([2024], $givenAway);
    }

    public function testAPageKeepsAYearWhoseRestPasses(): void
    {
        // 24 - 12 = 12 at 3 hospitals passes, so the hidden member stays hidden among enough allocations.
        $givenAway = CatalogYearBreakdown::givenAwayByMembers(
            [2024 => [1 => 8, 2 => 8, 3 => 8]],
            [1 => [2024 => [1 => 4, 2 => 4, 3 => 4]], 2 => [2024 => [1 => 4, 2 => 4, 3 => 4]]],
            [2 => true],
        );

        self::assertSame([], $givenAway);
    }

    public function testAYearAMemberHidesCountsAsRestOfThePage(): void
    {
        // Member 1 hides 2023 (4 at hospital 1) and, so that its total cannot give 2023 away, 2024 (12). Member 2 shows
        // 2023 (11) and 2024 (12). The page's 2023 minus member 2 leaves 4 at hospital 1, which fails; its 2024 minus
        // member 2 leaves 12 at 3 hospitals, which passes. Combining this with member 1's total stays possible: an
        // accepted residual risk (ADR 012).
        $member1 = [2023 => [1 => 4], 2024 => [1 => 4, 2 => 4, 3 => 4], 2025 => [1 => 5, 2 => 5, 3 => 5]];
        $member2 = [2023 => [1 => 1, 2 => 5, 3 => 5], 2024 => [1 => 4, 2 => 4, 3 => 4]];

        $givenAway = CatalogYearBreakdown::givenAwayByMembers(
            [2023 => [1 => 5, 2 => 5, 3 => 5], 2024 => [1 => 8, 2 => 8, 3 => 8], 2025 => [1 => 5, 2 => 5, 3 => 5]],
            [1 => $member1, 2 => $member2],
            [],
        );

        self::assertSame([2023], $givenAway);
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
