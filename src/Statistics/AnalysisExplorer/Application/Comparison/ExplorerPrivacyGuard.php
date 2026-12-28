<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\Comparison;

use App\Statistics\AnalysisExplorer\Application\ExplorerTimeAxisLevels;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\DTO\BoxPlotStats;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\User\Domain\Entity\User;

/**
 * The privacy rules of one Analysis Explorer result in their order (ADR 059, #2843), for the page and the CSV export:
 * the comparison rule first, so that a withheld result is not computed at all, then the small-cell rule, and last the data levels of a time axis (#2997).
 */
final readonly class ExplorerPrivacyGuard
{
    public function __construct(
        private ExplorerComparisonGate $comparisonGate,
        private ExplorerCellSuppressor $cellSuppressor,
        private ExplorerCasesPerHospitalReaderInterface $casesPerHospital,
        private CellSuppressionViewer $viewer,
        private ExplorerTimeAxisLevels $timeAxisLevels,
    ) {
    }

    /**
     * @param \Closure(): AnalysisRunResult $run computes the result; not called when the comparison rule withholds it
     *
     * @return AnalysisRunResult|null the result as this viewer may see it, null when it is withheld
     */
    public function run(AnalysisQuery $query, ?User $user, \Closure $run): ?AnalysisRunResult
    {
        if ($this->comparisonGate->isWithheld($query, $user)) {
            return null;
        }

        $result = $run();
        if ($this->lacksHospitals($query, $result, $user)) {
            return null;
        }

        return $this->timeAxisLevels->apply($query, $this->cellSuppressor->apply($query, $result, $user), $user);
    }

    /**
     * Fail closed (ADR 059): without contributing hospitals the rules above have nothing to check and would let the
     * values pass. Rows of zeros, such as filled gaps of a time axis, need no hospitals.
     */
    private function lacksHospitals(AnalysisQuery $query, AnalysisRunResult $result, ?User $user): bool
    {
        return null !== $this->viewer->ownHospitalIds($user)
            && array_any($result->rows, $this->hasValue(...))
            && [] === $this->casesPerHospital->cells($query);
    }

    private function hasValue(AnalysisResultRow $row): bool
    {
        return ($row->boxPlot instanceof BoxPlotStats && $row->boxPlot->count > 0)
            || array_any($row->metricValues, static fn (int|float|null $value): bool => null !== $value && 0.0 !== (float) $value);
    }
}
