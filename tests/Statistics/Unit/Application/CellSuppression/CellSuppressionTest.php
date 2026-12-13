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

    /**
     * Hidden together: 4 + 60 = 64 cases from hospitals 1, 2 and 3, which passes the rule.
     */
    public function testHiddenCellsThatPassTogetherNeedNoComplement(): void
    {
        $hidden = CellSuppression::partition([
            'a' => ['cases' => 50, 'hospitalIds' => [1, 2, 3]],
            'b' => ['cases' => 4, 'hospitalIds' => [1, 2, 3]],
            'c' => ['cases' => 60, 'hospitalIds' => [1, 2]],
        ], self::OWN);

        self::assertSame(['b' => CellSuppressionReason::Cases, 'c' => CellSuppressionReason::Hospitals], $hidden);
    }

    /**
     * Partition 120 + 130 + 6 + 4 = 260: 6 and 4 both come from hospital 4 only. Together they are 260 − 120 − 130 = 10
     * cases from one hospital, which fails the rule, so the smallest shown cell (120) is hidden as well: the hidden
     * cells then add up to 130 cases from hospitals 1–4.
     */
    public function testHiddenCellsThatFailTogetherGetTheSmallestShownCellAsComplement(): void
    {
        $hidden = CellSuppression::partition([
            'female' => ['cases' => 120, 'hospitalIds' => [1, 2, 3, 4]],
            'male' => ['cases' => 130, 'hospitalIds' => [1, 2, 3, 4]],
            'diverse' => ['cases' => 6, 'hospitalIds' => [4]],
            'unknown' => ['cases' => 4, 'hospitalIds' => [4]],
        ], self::OWN);

        self::assertSame([
            'diverse' => CellSuppressionReason::Hospitals,
            'unknown' => CellSuppressionReason::Hospitals,
            'female' => CellSuppressionReason::Complementary,
        ], $hidden);
    }

    /**
     * Two cells below 10 cases from different hospitals: 6 + 5 = 11 cases from hospitals 1–4 pass together.
     */
    public function testSmallCellsThatReachTheThresholdsTogetherNeedNoComplement(): void
    {
        $hidden = CellSuppression::partition([
            'a' => ['cases' => 50, 'hospitalIds' => [1, 2, 3]],
            'b' => ['cases' => 6, 'hospitalIds' => [1, 2, 3]],
            'c' => ['cases' => 5, 'hospitalIds' => [1, 2, 4]],
        ], self::OWN);

        self::assertSame(['b' => CellSuppressionReason::Cases, 'c' => CellSuppressionReason::Cases], $hidden);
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

    public function testOverlappingPartitionsCheckTheHiddenCellsOfEachPartitionTogether(): void
    {
        // A 2 × 3 matrix. Row a: a1 3 and a2 5 come from hospital 4 only; together 8 cases from one hospital fail, so
        // row a hides a3 (40 < row total 48). Each column then has one hidden cell and hides its row-b cell (30 each,
        // below the column totals 33, 35 and 70). Row a (48 cases), row b (90) and each column then pass together.
        $cell = static fn (int $cases, array $hospitalIds = [1, 2, 3]): array => ['cases' => $cases, 'hospitalIds' => $hospitalIds];
        $hidden = CellSuppression::partitions(
            [
                'a1' => $cell(3, [4]), 'a2' => $cell(5, [4]), 'a3' => $cell(40), 'a' => $cell(48, [1, 2, 3, 4]),
                'b1' => $cell(30), 'b2' => $cell(30), 'b3' => $cell(30), 'b' => $cell(90),
                '1' => $cell(33, [1, 2, 3, 4]), '2' => $cell(35, [1, 2, 3, 4]), '3' => $cell(70), 'grand' => $cell(138, [1, 2, 3, 4]),
            ],
            [['a1', 'a2', 'a3', 'a'], ['b1', 'b2', 'b3', 'b'], ['a1', 'b1', '1'], ['a2', 'b2', '2'], ['a3', 'b3', '3'], ['a', 'b', 'grand'], ['1', '2', '3', 'grand']],
            self::OWN,
        );

        self::assertSame([
            'a1' => CellSuppressionReason::Hospitals,
            'a2' => CellSuppressionReason::Hospitals,
            'a3' => CellSuppressionReason::Complementary,
            'b1' => CellSuppressionReason::Complementary,
            'b2' => CellSuppressionReason::Complementary,
            'b3' => CellSuppressionReason::Complementary,
        ], $hidden);
    }

    public function testHiddenCellsCountingHospitalsOnlyAreCheckedTogetherByTheHospitalRule(): void
    {
        // Hospitals 4 and 3 alone each fail; together hospitals 3 and 4 still fail, so the smallest shown cell joins.
        $hidden = CellSuppression::partitions(
            [
                'a' => ['cases' => 1, 'hospitalIds' => [4]],
                'b' => ['cases' => 1, 'hospitalIds' => [3]],
                'c' => ['cases' => 3, 'hospitalIds' => [1, 2, 3]],
                'd' => ['cases' => 4, 'hospitalIds' => [1, 2, 4]],
            ],
            [['a', 'b', 'c', 'd']],
            self::OWN,
            hospitalsOnly: true,
        );

        self::assertSame(['a' => CellSuppressionReason::Hospitals, 'b' => CellSuppressionReason::Hospitals, 'c' => CellSuppressionReason::Complementary], $hidden);
    }

    public function testCellsCountingHospitalsOnlyNeedTheHospitalRule(): void
    {
        self::assertNull(CellSuppression::hospitalReason([1, 2, 3], self::OWN), 'Three hospitals, whatever they count.');
        self::assertSame(CellSuppressionReason::Hospitals, CellSuppression::hospitalReason([1, 2], self::OWN));
        self::assertNull(CellSuppression::hospitalReason([], self::OWN), 'An empty cell hides nothing.');
    }
}
