<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\Comparison;

use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerDataBasis;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\Application\CellSuppression\CellSuppression;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\ComparisonPrivacyRule;
use App\User\Domain\Entity\User;

/**
 * The data basis of a shown allocation analysis (ADR 059, section 5), or null when it may not be shown to the viewer:
 *
 * - The total passes the comparison rule and its remainder check like a result of its own (ADR 058).
 * - The evaluated allocations and the ones left out pass the small-cell rule, because the line gives both.
 * - A result with a hidden grand total has no data basis, because the line would give that total.
 *
 * Analyses of the hospitals data source count hospitals and have no data basis.
 */
final readonly class ExplorerDataBasisFactory
{
    public function __construct(
        private ExplorerCasesPerHospitalReaderInterface $casesPerHospital,
        private CellSuppressionViewer $viewer,
    ) {
    }

    public function create(AnalysisQuery $query, AnalysisRunResult $result, ?User $user): ?ExplorerDataBasis
    {
        if (AnalysisDataSourceKey::Allocations !== $query->dataSourceKey || null !== $result->grandTotalSuppressedLabel()) {
            return null;
        }

        $own = $this->viewer->ownHospitalIds($user);
        $counts = $this->casesPerHospital->dataBasis($query, null !== $own && !$this->isOwnScope($query, $own));
        $total = array_sum(array_column($counts, 'total'));
        if (0 === $total) {
            return null;
        }

        if (null !== $own && !$this->isShown($query, $counts, $own)) {
            return null;
        }

        return new ExplorerDataBasis(array_sum(array_column($counts, 'included')), $total);
    }

    /**
     * @param array<int, array{total: int, included: int, all: int}> $counts
     * @param list<int>                                              $own
     */
    private function isShown(AnalysisQuery $query, array $counts, array $own): bool
    {
        $totals = array_map(static fn (array $count): array => ['scope' => $count['total'], 'all' => $count['all']], $counts);
        if (true !== ComparisonPrivacyRule::isShownWithRemainder($totals, $own)) {
            return false;
        }

        // Reference hospitals count as own cells, as in ExplorerCellSuppressor.
        $ownCells = [...$own, ...$query->referenceHospitalIds];
        $included = array_filter(array_map(static fn (array $count): int => $count['included'], $counts));
        $leftOut = array_filter(array_map(static fn (array $count): int => $count['total'] - $count['included'], $counts));

        return array_all(
            [$included, $leftOut],
            static fn (array $cases): bool => !CellSuppression::reason(array_sum($cases), array_keys($cases), $ownCells) instanceof CellSuppressionReason,
        );
    }

    /**
     * A scope of the viewer's own hospitals needs no remainder check, so all assignments are not read.
     *
     * @param list<int> $own
     */
    private function isOwnScope(AnalysisQuery $query, array $own): bool
    {
        $hospitalIds = $query->scopeCriteria->hospitalIds;

        return null !== $hospitalIds && [] === array_diff($hospitalIds, $own);
    }
}
