<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\CellSuppression;

use App\Statistics\Application\CellSuppression\CellSuppression;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use PHPUnit\Framework\TestCase;

/**
 * Hospitals 1–4 are foreign, 9 is the viewer's own. Thresholds: 10 cases, 3 contributing and 2 foreign hospitals.
 */
final class CellSuppressionTest extends TestCase
{
    private const array OWN = [9];

    public function testCellsWithEnoughCasesAndHospitalsAreShown(): void
    {
        self::assertNull(CellSuppression::reason(10, [1, 2, 3], self::OWN));
        // Own hospital counts towards the three contributing ones; two foreign remain.
        self::assertNull(CellSuppression::reason(25, [1, 2, 9], self::OWN));
    }

    public function testFewerThanTenCasesShowAsCases(): void
    {
        self::assertSame(CellSuppressionReason::Cases, CellSuppression::reason(9, [1, 2, 3], self::OWN));
    }

    public function testTooFewHospitalsWinOverTooFewCases(): void
    {
        // 2 contributing hospitals.
        self::assertSame(CellSuppressionReason::Hospitals, CellSuppression::reason(500, [1, 2], self::OWN));
        // 3 contributing, but only 1 foreign.
        self::assertSame(CellSuppressionReason::Hospitals, CellSuppression::reason(500, [1, 9, 9], self::OWN));
        self::assertSame(CellSuppressionReason::Hospitals, CellSuppression::reason(3, [1, 2], self::OWN));
    }

    public function testCellsOfTheViewersOwnHospitalsAndEmptyCellsAreShown(): void
    {
        self::assertNull(CellSuppression::reason(2, [9], self::OWN));
        self::assertNull(CellSuppression::reason(0, [], self::OWN));
    }

    public function testCellsWithoutKnownHospitalsFailClosed(): void
    {
        self::assertSame(CellSuppressionReason::Hospitals, CellSuppression::reason(40, [], self::OWN));
    }

    /**
     * Partition 50 + 30 + 12 + 4 = 96: only the 4 is too small, so 96 − 50 − 30 − 12 would give it away.
     * The smallest shown cell (12) is hidden as well.
     */
    public function testASingleHiddenCellGetsTheSmallestShownCellAsComplement(): void
    {
        $hidden = CellSuppression::partition([
            'a' => ['cases' => 50, 'hospitalIds' => [1, 2, 3]],
            'b' => ['cases' => 30, 'hospitalIds' => [1, 2, 3]],
            'c' => ['cases' => 12, 'hospitalIds' => [1, 2, 3]],
            'd' => ['cases' => 4, 'hospitalIds' => [1, 2, 3]],
        ], self::OWN);

        self::assertSame(['d' => CellSuppressionReason::Cases, 'c' => CellSuppressionReason::Complementary], $hidden);
    }

    public function testTwoHiddenCellsNeedNoComplement(): void
    {
        $hidden = CellSuppression::partition([
            'a' => ['cases' => 50, 'hospitalIds' => [1, 2, 3]],
            'b' => ['cases' => 4, 'hospitalIds' => [1, 2, 3]],
            'c' => ['cases' => 60, 'hospitalIds' => [1, 2]],
        ], self::OWN);

        self::assertSame(['b' => CellSuppressionReason::Cases, 'c' => CellSuppressionReason::Hospitals], $hidden);
    }

    public function testTheComplementSkipsCellsOfTheViewersOwnHospitalsAndEmptyCells(): void
    {
        // The viewer knows the own-only cell (5) anyway, and an empty cell hides nothing.
        $hidden = CellSuppression::partition([
            'a' => ['cases' => 50, 'hospitalIds' => [1, 2, 3]],
            'own' => ['cases' => 5, 'hospitalIds' => [9]],
            'empty' => ['cases' => 0, 'hospitalIds' => []],
            'b' => ['cases' => 20, 'hospitalIds' => [1, 2, 4]],
            'c' => ['cases' => 3, 'hospitalIds' => [1, 2, 3]],
        ], self::OWN);

        self::assertSame(['c' => CellSuppressionReason::Cases, 'b' => CellSuppressionReason::Complementary], $hidden);
    }

    public function testOverlappingPartitionsRepeatTheComplementUntilStable(): void
    {
        // #1859, a 2 × 2 matrix: a1 4 is hidden; row a hides a2 (20 < row total 24), column 1 hides b1 (15); row b then
        // has one hidden cell and hides b2 (25).
        $cell = static fn (int $cases): array => ['cases' => $cases, 'hospitalIds' => [1, 2, 3]];
        $hidden = CellSuppression::partitions(
            ['a1' => $cell(4), 'a2' => $cell(20), 'b1' => $cell(15), 'b2' => $cell(25), 'a' => $cell(24), 'b' => $cell(40), '1' => $cell(19), '2' => $cell(45)],
            [['a1', 'a2', 'a'], ['b1', 'b2', 'b'], ['a1', 'b1', '1'], ['a2', 'b2', '2']],
            self::OWN,
        );

        self::assertSame(['a1' => CellSuppressionReason::Cases, 'a2' => CellSuppressionReason::Complementary, 'b1' => CellSuppressionReason::Complementary, 'b2' => CellSuppressionReason::Complementary], $hidden);
    }

    public function testCellsCountingHospitalsOnlyNeedTheHospitalRule(): void
    {
        self::assertNull(CellSuppression::hospitalReason([1, 2, 3], self::OWN), 'Three hospitals, whatever they count.');
        self::assertSame(CellSuppressionReason::Hospitals, CellSuppression::hospitalReason([1, 2], self::OWN));
        self::assertNull(CellSuppression::hospitalReason([], self::OWN), 'An empty cell hides nothing.');
    }
}
