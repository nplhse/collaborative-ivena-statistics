<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\TopList;

use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\TopList\TopListComparisonAssembler;
use App\Statistics\Application\TopList\TopListRanking;
use PHPUnit\Framework\TestCase;

/**
 * Ranking of 100 cases: Alpha 60, Beta 30, Gamma 6 (only foreign hospitals 1–3), Delta 4 (only the viewer's
 * hospital 9).
 */
final class TopListRankingCellSuppressionTest extends TestCase
{
    public function testAdministratorsSeeEveryCell(): void
    {
        $ranking = $this->ranking(limit: 10)->withCellSuppression(null);

        self::assertSame([60, 30, 6, 4], array_map(static fn (\App\Statistics\Application\TopList\TopListRankedRow $row): int => $row->count, $ranking->rows));
        self::assertFalse($ranking->hasSuppressedRows());
    }

    public function testACompleteRankingHidesTheSmallCellAndTheSmallestShownForeignCell(): void
    {
        // 4 rows below the limit of 10: the list is complete and adds up to the total of 100.
        $ranking = $this->ranking(limit: 10)->withCellSuppression([9]);

        self::assertSame(
            [null, CellSuppressionReason::Complementary, CellSuppressionReason::Cases, null],
            array_map(static fn (\App\Statistics\Application\TopList\TopListRankedRow $row): ?CellSuppressionReason => $row->suppression, $ranking->rows),
        );
        // Hidden rows lose count and share; ranks stay.
        self::assertSame([60, 0, 0, 4], array_map(static fn (\App\Statistics\Application\TopList\TopListRankedRow $row): int => $row->count, $ranking->rows));
        self::assertSame([60.0, 0.0, 0.0, 4.0], array_map(static fn (\App\Statistics\Application\TopList\TopListRankedRow $row): float => $row->share, $ranking->rows));
        self::assertSame([1, 2, 3, 4], array_map(static fn (\App\Statistics\Application\TopList\TopListRankedRow $row): int => $row->rank, $ranking->rows));
    }

    public function testATruncatedRankingOnlyHidesTheSmallCell(): void
    {
        // Limit 4 reached: further values may exist, the rows do not add up to the total.
        $ranking = $this->ranking(limit: 4)->withCellSuppression([9]);

        self::assertSame(
            [null, null, CellSuppressionReason::Cases, null],
            array_map(static fn (\App\Statistics\Application\TopList\TopListRankedRow $row): ?CellSuppressionReason => $row->suppression, $ranking->rows),
        );
    }

    public function testComparisonHidesTheCountsAndDeltasOfAHiddenSide(): void
    {
        $rankingA = $this->ranking(limit: 4)->withCellSuppression([9]);
        $rankingB = $this->ranking(limit: 4)->withCellSuppression(null);

        $gamma = new TopListComparisonAssembler()->assemble($rankingA, $rankingB)->rowsA[2];

        self::assertSame(
            [CellSuppressionReason::Cases, null, null, null, 6, null, null],
            [$gamma->suppressionA, $gamma->suppressionB, $gamma->countA, $gamma->shareA, $gamma->countB, $gamma->deltaCount, $gamma->deltaShare],
        );
        self::assertSame(0, $gamma->rankMovement);
    }

    private function ranking(int $limit): TopListRanking
    {
        return TopListRanking::fromAggregates([
            ['label' => 'Alpha', 'count' => 60, 'entityId' => 1, 'hospitalIds' => [1, 2, 3]],
            ['label' => 'Beta', 'count' => 30, 'entityId' => 2, 'hospitalIds' => [1, 2, 3]],
            ['label' => 'Gamma', 'count' => 6, 'entityId' => 3, 'hospitalIds' => [1, 2, 3]],
            ['label' => 'Delta', 'count' => 4, 'entityId' => 4, 'hospitalIds' => [9]],
        ], 100, $limit);
    }
}
