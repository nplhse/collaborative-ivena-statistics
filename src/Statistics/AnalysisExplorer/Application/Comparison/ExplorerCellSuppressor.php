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
 *   hospitals come from {@see ExplorerCasesPerHospitalReaderInterface::cells()}; for a transport-time box plot these are
 *   the allocations with a valid transport time, the values the box is drawn from (#2862).
 * - Partitions (a hidden cell gets a hidden complement): all buckets of a result without series; in a matrix every row
 *   and every column with its total, and the row totals and column totals, repeated until stable. Axes where one case
 *   falls into several buckets (clinical resources and features) only hide single cells.
 * - Every metric of a hidden cell is hidden (shares, means, medians and percentiles follow their cell). A rate is also
 *   hidden when its numerator has fewer than ScopePrivacyPolicy::MIN_CASES_PER_CELL cases.
 * - Cells that count hospitals (the hospitals data source, profiles of one value per hospital) only need the hospital
 *   rule. The box plot of a per-hospital allocation profile (allocations or median transport time per hospital, #2821)
 *   and minimum and maximum of the allocations (#3198) need ScopePrivacyPolicy::MIN_HOSPITALS_FOR_LOCATION_MEASURES
 *   hospitals in the cell; beds are master data.
 * - The minimum and maximum of all rows are hidden when a row hides its own: they could be the hidden value.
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

    private const array EXTREMES = [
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

            $rows[] = new AnalysisResultRow($row->bucket, $row->bucketLabel, $row->seriesKey, $row->seriesLabel, $values, $row->boxPlot);
        }

        return $result->withSuppression($rows, $this->totals($result, $labels), $labels);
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

        // A row without a known cell is empty. When it still has a value, its hospitals are unknown and it is hidden (#3286).
        foreach ($result->rows as $row) {
            $cells[AnalysisRunResult::cellKey($row->bucket, $row->seriesKey)] ??= ['cases' => $this->hasValue($row) ? 1 : 0, 'hospitalIds' => []];
        }

        return $cells;
    }

    private function hasValue(AnalysisResultRow $row): bool
    {
        return $row->boxPlot instanceof BoxPlotStats
            || array_any($row->metricValues, static fn (int|float|null $value): bool => null !== $value && 0.0 !== (float) $value);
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
            if (\in_array($metric, self::EXTREMES, true)
                && $metric->isHospitalAllocationFigure()
                && null !== $value
                && \count($cell['hospitalIds'] ?? []) < ScopePrivacyPolicy::MIN_HOSPITALS_FOR_LOCATION_MEASURES) {
                $hidden[$metricKey] = CellSuppressionReason::LocationMeasures;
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
     * Hidden totals are null, and so are the minimum and maximum of all rows when a row hides its own.
     *
     * @param array<string, array<string, string>> $labels
     */
    private function totals(AnalysisRunResult $result, array &$labels): AnalysisTotals
    {
        $total = AnalysisRunResult::TOTAL;
        $grandKey = AnalysisRunResult::cellKey($total, $total);
        $grand = $result->totals->grand;
        foreach (self::EXTREMES as $metric) {
            if (null !== ($grand[$metric->value] ?? null) && $this->isHiddenInARow($metric, $result->rows, $labels)) {
                $grand[$metric->value] = null;
                $labels[$grandKey][$metric->value] = $this->label->label(CellSuppressionReason::Complementary);
            }
        }

        $hide = static fn (array $values, string $key): array => isset($labels[$key][AnalysisRunResult::ALL_METRICS])
            ? array_fill_keys(array_keys($values), null)
            : $values;

        $byRow = [];
        foreach ($result->totals->byRow as $bucket => $values) {
            $byRow[$bucket] = $hide($values, AnalysisRunResult::cellKey((string) $bucket, $total));
        }
        $byColumn = [];
        foreach ($result->totals->byColumn as $series => $values) {
            $byColumn[$series] = $hide($values, AnalysisRunResult::cellKey($total, (string) $series));
        }

        return new AnalysisTotals($hide($grand, $grandKey), $byRow, $byColumn);
    }

    /**
     * @param list<AnalysisResultRow>              $rows
     * @param array<string, array<string, string>> $labels
     */
    private function isHiddenInARow(AnalysisMetricKey $metric, array $rows, array $labels): bool
    {
        return array_any($rows, static function (AnalysisResultRow $row) use ($metric, $labels): bool {
            $cell = $labels[AnalysisRunResult::cellKey($row->bucket, $row->seriesKey)] ?? [];

            return isset($cell[AnalysisRunResult::ALL_METRICS]) || isset($cell[$metric->value]);
        });
    }

    private function overlaps(AnalysisAxisRef $axis): bool
    {
        return ClinicalIndicatorDefinitions::isUnpivotDimension($axis->toRegistryKey());
    }

    private function isPerHospitalProfile(AnalysisMetricKey $metricKey): bool
    {
        $profile = $this->profileRegistry->profileFor($metricKey);

        return $profile instanceof ExplorerMetricProfileDefinition
            && !\in_array($profile->valueSource, [ExplorerDistributionValueSource::AllocationTransportTime, ExplorerDistributionValueSource::PluginMeasure], true);
    }
}
