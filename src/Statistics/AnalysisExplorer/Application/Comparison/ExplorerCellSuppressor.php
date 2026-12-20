<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\Comparison;

use App\Statistics\AnalysisExplorer\Application\ExplorerMetricProfileRegistry;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisTotals;
use App\Statistics\AnalysisExplorer\Domain\DTO\BoxPlotStats;
use App\Statistics\AnalysisExplorer\Domain\DTO\ExplorerMetricProfileDefinition;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerDistributionValueSource;
use App\Statistics\Application\CellSuppression\CellSuppression;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\Mapping\ClinicalIndicatorDefinitions;
use App\Statistics\Application\ScopePrivacyPolicy;
use App\User\Domain\Entity\User;

/**
 * Applies the small-cell rule (#1858) to one Analysis Explorer result (#1859) for viewers who are not administrators.
 *
 * - Cells are the result's bucket × series combinations, plus the row, column and grand totals. Their cases and
 *   hospitals come from {@see ExplorerCasesPerHospitalReaderInterface::cells()}.
 * - Partitions (a hidden cell gets a hidden complement): all buckets of a result without series; in a matrix every row
 *   and every column with its total, and the row totals and column totals, repeated until stable. Axes where one case
 *   falls into several buckets (clinical resources and features) only hide single cells.
 * - Every metric of a hidden cell is hidden (shares, means, medians and percentiles follow their cell). A rate is also
 *   hidden when its numerator has fewer than ScopePrivacyPolicy::MIN_CASES_PER_CELL cases.
 * - Cells that count hospitals (the hospitals data source, profiles of one value per hospital) only need the hospital
 *   rule. Minimum and maximum of hospital values are never shown, and per-hospital box plots end at the quartiles.
 *   Median and quartiles of a per-hospital allocation profile (allocations or median transport time per hospital)
 *   need ScopePrivacyPolicy::MIN_HOSPITALS_FOR_LOCATION_MEASURES hospitals in the cell (#2821); beds are master data.
 * - Reference hospitals of a comparison count as the viewer's own: the viewer holds Benchmarking on each of them.
 */
final readonly class ExplorerCellSuppressor
{
    private const array RATE_METRICS = [
        AnalysisMetricKey::ResusRate,
        AnalysisMetricKey::CprRate,
        AnalysisMetricKey::ShockRate,
        AnalysisMetricKey::VentilationRate,
        AnalysisMetricKey::CathlabRate,
        AnalysisMetricKey::PregnancyRate,
        AnalysisMetricKey::WorkAccidentRate,
        AnalysisMetricKey::WithPhysicianRate,
        AnalysisMetricKey::InfectionRate,
    ];

    private const array SINGLE_HOSPITAL_METRICS = [
        AnalysisMetricKey::MinBeds,
        AnalysisMetricKey::MaxBeds,
        AnalysisMetricKey::MinAllocations,
        AnalysisMetricKey::MaxAllocations,
    ];

    public function __construct(
        private ExplorerCasesPerHospitalReaderInterface $casesPerHospital,
        private CellSuppressionViewer $viewer,
        private CellSuppressionLabel $label,
        private ExplorerMetricProfileRegistry $profileRegistry,
    ) {
    }

    public function apply(AnalysisQuery $query, AnalysisRunResult $result, ?User $user): AnalysisRunResult
    {
        $own = $this->viewer->ownHospitalIds($user);
        if (null === $own || [] === $result->rows) {
            return $result;
        }
        // Reference hospitals carry the viewer's Benchmarking grant: their series is shown like an own hospital's.
        $own = array_values(array_unique([...$own, ...$query->referenceHospitalIds]));

        $hospitalsOnly = AnalysisDataSourceKey::Hospitals === $query->dataSourceKey || $this->isPerHospitalProfile($result->visualMetricKey);
        $cells = $this->cells($query, $result);
        $hidden = CellSuppression::partitions($cells, $this->partitions($query, $result, $cells), $own, $hospitalsOnly);

        $labels = [];
        foreach ($hidden as $key => $reason) {
            $labels[(string) $key][AnalysisRunResult::ALL_METRICS] = $this->label->label($reason);
        }

        $rows = [];
        foreach ($result->rows as $row) {
            $key = AnalysisRunResult::cellKey($row->bucket, $row->seriesKey);
            if (isset($labels[$key])) {
                $rows[] = new AnalysisResultRow($row->bucket, $row->bucketLabel, $row->seriesKey, $row->seriesLabel, array_fill_keys(array_keys($row->metricValues), null));
                continue;
            }

            if ($this->hasTooFewHospitalsForLocationMeasures($row, $result->visualMetricKey)) {
                $values = $row->metricValues;
                $values[$result->visualMetricKey->value] = null;
                // The whole box: the profile table shows one label per cell.
                $labels[$key][AnalysisRunResult::ALL_METRICS] = $this->label->label(CellSuppressionReason::LocationMeasures);
                $rows[] = new AnalysisResultRow($row->bucket, $row->bucketLabel, $row->seriesKey, $row->seriesLabel, $values);
                continue;
            }
            $values = $row->metricValues;
            foreach ($this->hiddenMetrics($row, $cells[$key] ?? null, $own) as $metricKey => $reason) {
                $values[$metricKey] = null;
                $labels[$key][$metricKey] = $this->label->label($reason);
            }

            $rows[] = new AnalysisResultRow($row->bucket, $row->bucketLabel, $row->seriesKey, $row->seriesLabel, $values, $this->boxPlotFor($row, $result->visualMetricKey));
        }

        return $result->withSuppression($rows, $this->totals($result->totals, $labels), $labels);
    }

    /**
     * @return array<string, array{cases: int, hospitalIds: list<int>}>
     */
    private function cells(AnalysisQuery $query, AnalysisRunResult $result): array
    {
        /** @var array<string, array{cases: int, hospitals: array<int, true>}> $sums */
        $sums = [];
        $add = static function (string $key, int $hospitalId, int $cases) use (&$sums): void {
            $sums[$key]['cases'] = ($sums[$key]['cases'] ?? 0) + $cases;
            $sums[$key]['hospitals'][$hospitalId] = true;
        };

        $hasSeries = $result->hasSeries();
        foreach ($this->casesPerHospital->cells($query) as $cell) {
            $add(AnalysisRunResult::cellKey($cell['bucket'], $cell['series']), $cell['hospitalId'], $cell['cases']);
            $add(AnalysisRunResult::cellKey(AnalysisRunResult::TOTAL, AnalysisRunResult::TOTAL), $cell['hospitalId'], $cell['cases']);
            if ($hasSeries) {
                $add(AnalysisRunResult::cellKey($cell['bucket'], AnalysisRunResult::TOTAL), $cell['hospitalId'], $cell['cases']);
                $add(AnalysisRunResult::cellKey(AnalysisRunResult::TOTAL, $cell['series']), $cell['hospitalId'], $cell['cases']);
            }
        }

        $cells = [];
        foreach ($sums as $key => $sum) {
            $cells[$key] = ['cases' => $sum['cases'], 'hospitalIds' => array_keys($sum['hospitals'])];
        }

        // A box plot of single cases is judged by the values it is drawn from.
        foreach ($result->rows as $row) {
            $key = AnalysisRunResult::cellKey($row->bucket, $row->seriesKey);
            $cells[$key] ??= ['cases' => 0, 'hospitalIds' => []];
            if ($row->boxPlot instanceof BoxPlotStats && !$this->isPerHospitalProfile($result->visualMetricKey)) {
                $cells[$key]['cases'] = $row->boxPlot->count;
            }
        }

        return $cells;
    }

    /**
     * @param array<string, array{cases: int, hospitalIds: list<int>}> $cells
     *
     * @return list<list<string>>
     */
    private function partitions(AnalysisQuery $query, AnalysisRunResult $result, array $cells): array
    {
        if ($this->overlaps($query->rowAxis) || ($query->columnAxis instanceof AnalysisAxisRef && $this->overlaps($query->columnAxis))) {
            return [];
        }

        $total = AnalysisRunResult::TOTAL;
        $grandKey = AnalysisRunResult::cellKey($total, $total);
        if (!$result->hasSeries()) {
            $buckets = array_values(array_unique(array_map(static fn (AnalysisResultRow $row): string => AnalysisRunResult::cellKey($row->bucket, null), $result->rows)));

            return [[...$buckets, $grandKey]];
        }

        $byRow = [];
        $byColumn = [];
        foreach (array_keys($cells) as $key) {
            $parts = explode("\u{1F}", $key, 2);
            $bucket = $parts[0];
            $series = $parts[1] ?? '';
            if ($total === $bucket || $total === $series) {
                continue;
            }
            $byRow[$bucket][] = $key;
            $byColumn[$series][] = $key;
        }

        $partitions = [];
        foreach ($byRow as $bucket => $keys) {
            $partitions[] = [...$keys, AnalysisRunResult::cellKey((string) $bucket, $total)];
        }
        foreach ($byColumn as $series => $keys) {
            $partitions[] = [...$keys, AnalysisRunResult::cellKey($total, (string) $series)];
        }
        $partitions[] = [...array_map(static fn (int|string $bucket): string => AnalysisRunResult::cellKey((string) $bucket, $total), array_keys($byRow)), $grandKey];
        $partitions[] = [...array_map(static fn (int|string $series): string => AnalysisRunResult::cellKey($total, (string) $series), array_keys($byColumn)), $grandKey];

        return $partitions;
    }

    /**
     * Metrics of a shown cell that are hidden on their own.
     *
     * @param array{cases: int, hospitalIds: list<int>}|null $cell
     * @param list<int>                                      $own
     *
     * @return array<string, CellSuppressionReason>
     */
    private function hiddenMetrics(AnalysisResultRow $row, ?array $cell, array $own): array
    {
        $hidden = [];
        foreach ($row->metricValues as $metricKey => $value) {
            $metric = AnalysisMetricKey::tryFrom($metricKey);
            if (\in_array($metric, self::SINGLE_HOSPITAL_METRICS, true) && null !== $value) {
                $hidden[$metricKey] = CellSuppressionReason::Hospitals;
                continue;
            }

            if (!\in_array($metric, self::RATE_METRICS, true) || null === $value || null === $cell) {
                continue;
            }

            // Rates are COUNT(*) FILTER (...) / COUNT(*) × 100 over the cell's cases.
            $numerator = (int) round((float) $value * (float) $cell['cases'] / 100.0);
            $reason = CellSuppression::reason($numerator, $cell['hospitalIds'], $own);
            if (CellSuppressionReason::Cases === $reason) {
                $hidden[$metricKey] = $reason;
            }
        }

        return $hidden;
    }

    private function hasTooFewHospitalsForLocationMeasures(AnalysisResultRow $row, AnalysisMetricKey $visualMetricKey): bool
    {
        return $row->boxPlot instanceof BoxPlotStats
            && $visualMetricKey->isDistributionProfile()
            && $visualMetricKey->isHospitalAllocationFigure()
            && $row->boxPlot->count < ScopePrivacyPolicy::MIN_HOSPITALS_FOR_LOCATION_MEASURES;
    }

    /**
     * Whiskers of a per-hospital profile are single hospitals' values: they end at the quartiles.
     */
    private function boxPlotFor(AnalysisResultRow $row, AnalysisMetricKey $visualMetricKey): ?BoxPlotStats
    {
        if (!$row->boxPlot instanceof BoxPlotStats || !$this->isPerHospitalProfile($visualMetricKey)) {
            return $row->boxPlot;
        }

        return new BoxPlotStats($row->boxPlot->count, null, $row->boxPlot->p25, $row->boxPlot->median, $row->boxPlot->p75, null);
    }

    /**
     * Totals of hidden totals and of metrics hidden everywhere (minimum and maximum) are null.
     *
     * @param array<string, array<string, string>> $labels
     */
    private function totals(AnalysisTotals $totals, array &$labels): AnalysisTotals
    {
        $total = AnalysisRunResult::TOTAL;
        $hideMetrics = function (array $values, string $key) use (&$labels): array {
            foreach ($values as $metricKey => $value) {
                if (null !== $value && \in_array(AnalysisMetricKey::tryFrom((string) $metricKey), self::SINGLE_HOSPITAL_METRICS, true)) {
                    $values[$metricKey] = null;
                    $labels[$key][(string) $metricKey] = $this->label->label(CellSuppressionReason::Hospitals);
                }
            }

            return isset($labels[$key][AnalysisRunResult::ALL_METRICS]) ? array_fill_keys(array_keys($values), null) : $values;
        };

        $byRow = [];
        foreach ($totals->byRow as $bucket => $values) {
            $byRow[$bucket] = $hideMetrics($values, AnalysisRunResult::cellKey((string) $bucket, $total));
        }
        $byColumn = [];
        foreach ($totals->byColumn as $series => $values) {
            $byColumn[$series] = $hideMetrics($values, AnalysisRunResult::cellKey($total, (string) $series));
        }

        return new AnalysisTotals($hideMetrics($totals->grand, AnalysisRunResult::cellKey($total, $total)), $byRow, $byColumn);
    }

    private function overlaps(AnalysisAxisRef $axis): bool
    {
        return ClinicalIndicatorDefinitions::isUnpivotDimension($axis->toRegistryKey());
    }

    private function isPerHospitalProfile(AnalysisMetricKey $metricKey): bool
    {
        $profile = $this->profileRegistry->profileFor($metricKey);

        return $profile instanceof ExplorerMetricProfileDefinition && ExplorerDistributionValueSource::AllocationTransportTime !== $profile->valueSource;
    }
}
