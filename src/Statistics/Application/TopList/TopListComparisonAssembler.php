<?php

declare(strict_types=1);

namespace App\Statistics\Application\TopList;

use App\Statistics\Application\CellSuppression\CellSuppressionReason;

final readonly class TopListComparisonAssembler
{
    public function assemble(TopListRanking $rankingA, TopListRanking $rankingB): TopListComparison
    {
        $byIdentityA = $this->indexByIdentity($rankingA);
        $byIdentityB = $this->indexByIdentity($rankingB);

        $rowsA = [];
        foreach ($rankingA->rows as $rowA) {
            $rowsA[] = $this->join($rowA, $byIdentityB[$rowA->identity] ?? null);
        }

        $rowsB = [];
        foreach ($rankingB->rows as $rowB) {
            $rowsB[] = $this->join($byIdentityA[$rowB->identity] ?? null, $rowB);
        }

        return new TopListComparison(
            $rowsA,
            $rowsB,
            $rankingA->totalAllocations,
            $rankingB->totalAllocations,
            $rankingA->truncated || $rankingB->truncated,
        );
    }

    /**
     * @return array<string, TopListRankedRow>
     */
    private function indexByIdentity(TopListRanking $ranking): array
    {
        $byIdentity = [];
        foreach ($ranking->rows as $row) {
            $byIdentity[$row->identity] = $row;
        }

        return $byIdentity;
    }

    private function join(?TopListRankedRow $rowA, ?TopListRankedRow $rowB): TopListComparisonRow
    {
        $source = $rowA ?? $rowB;
        if (!$source instanceof TopListRankedRow) {
            throw new \InvalidArgumentException('Comparison join requires at least one ranked row.');
        }

        $onlyInA = $rowA instanceof TopListRankedRow && !$rowB instanceof TopListRankedRow;
        $onlyInB = $rowB instanceof TopListRankedRow && !$rowA instanceof TopListRankedRow;

        $deltaCount = null;
        $deltaShare = null;
        $rankMovement = null;
        // #1858: a hidden side hides the deltas too, otherwise they would give its count away.
        $hidden = $rowA?->suppression instanceof CellSuppressionReason || $rowB?->suppression instanceof CellSuppressionReason;
        if ($rowA instanceof TopListRankedRow && $rowB instanceof TopListRankedRow) {
            $deltaCount = $hidden ? null : $rowB->count - $rowA->count;
            // #2998: shares are unrounded; the change is taken between the rounded shares, as they are shown.
            $deltaShare = $hidden ? null : round(round($rowB->share, 1) - round($rowA->share, 1), 1);
            $rankMovement = $rowA->rank - $rowB->rank;
        } elseif ($rowB instanceof TopListRankedRow && !$hidden) {
            $deltaCount = $rowB->count;
            $deltaShare = round($rowB->share, 1);
        }

        return new TopListComparisonRow(
            $source->identity,
            $source->label,
            $rowA?->rank,
            $rowA?->suppression instanceof CellSuppressionReason ? null : $rowA?->count,
            $rowA?->suppression instanceof CellSuppressionReason ? null : $rowA?->share,
            $rowB?->rank,
            $rowB?->suppression instanceof CellSuppressionReason ? null : $rowB?->count,
            $rowB?->suppression instanceof CellSuppressionReason ? null : $rowB?->share,
            $deltaCount,
            $deltaShare,
            $rankMovement,
            $onlyInA,
            $onlyInB,
            $source->entityId,
            $source->publicId,
            null,
            $rowA?->suppression,
            $rowB?->suppression,
        );
    }
}
