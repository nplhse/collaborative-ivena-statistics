<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevelMap;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevels;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\User\Domain\Entity\User;
use Psr\Clock\ClockInterface;

/**
 * The data level of each period of a time axis in the rows, and the years of a seasonal axis (#2997). A period without data has no value. A period is
 * incomplete when it is running, when the selection cuts it off, or when data is missing in it; the last reason only
 * counts for viewers who may see the data of every hospital of the scope ({@see TimeSeriesDataLevels}).
 */
final readonly class ExplorerTimeAxisLevels
{
    public function __construct(
        private TimeSeriesDataLevels $dataLevels,
        private CellSuppressionViewer $viewer,
        private ClockInterface $clock,
    ) {
    }

    public function apply(AnalysisQuery $query, AnalysisRunResult $result, ?User $user): AnalysisRunResult
    {
        $rowGrain = $query->rowAxis->isTemporalPrimary() ? $query->rowAxis->resolvedGrain() : AnalysisDimensionGrain::Total;
        $columnGrain = $query->columnAxis?->isTemporalPrimary() ? $query->columnAxis->resolvedGrain() : AnalysisDimensionGrain::Total;
        if ([] === $result->rows || (!$rowGrain->isTemporal() && !$columnGrain->isSeasonal())) {
            return $result;
        }

        $map = $this->dataLevels->forScope($query->scopeCriteria, TimeSeriesGrain::Day, $this->viewer->context($user));
        $years = $rowGrain->isSeasonal() || $columnGrain->isSeasonal() ? $this->yearsWithData($map, $query->periodBounds) : null;
        if (!$rowGrain->isTemporal()) {
            return $result->withDataLevels($result->rows, [], $years);
        }

        /** @var array<array-key, bool> $withCases PHP turns numeric buckets such as 202412 into integer keys */
        $withCases = [];
        foreach ($result->rows as $row) {
            $withCases[$row->bucket] = ($withCases[$row->bucket] ?? false) || $this->hasCases($row, $result);
        }

        $levels = $rowGrain->isSeasonal()
            ? $this->seasonalLevels($map, $rowGrain, $query->periodBounds, $withCases)
            : $this->chronologicalLevels($map, $rowGrain, $query->periodBounds, $withCases);

        $noValues = array_fill_keys(array_map(static fn (AnalysisMetricKey $metricKey): string => $metricKey->value, $result->metricKeys), null);

        return $result->withDataLevels(
            array_map(static fn (AnalysisResultRow $row): AnalysisResultRow => TimeSeriesDataLevel::Missing === $levels[$row->bucket]
                ? new AnalysisResultRow($row->bucket, $row->bucketLabel, $row->seriesKey, $row->seriesLabel, $noValues)
                : $row, $result->rows),
            $levels,
            $years,
        );
    }

    /**
     * @param array<array-key, bool> $withCases
     *
     * @return array<array-key, TimeSeriesDataLevel>
     */
    private function chronologicalLevels(TimeSeriesDataLevelMap $map, AnalysisDimensionGrain $grain, StatisticsPeriodBounds $bounds, array $withCases): array
    {
        $levels = [];
        foreach ($withCases as $bucket => $hasCases) {
            $levels[$bucket] = $this->periodLevel($map, $grain, (string) $bucket, $bounds, $hasCases);
        }

        return $levels;
    }

    /**
     * A seasonal bucket is complete when its period is complete in every year that has data for it, and in as many years
     * as the other buckets. Week 53 is not compared with the others, because few years have it.
     *
     * @param array<array-key, bool> $withCases
     *
     * @return array<array-key, TimeSeriesDataLevel>
     */
    private function seasonalLevels(TimeSeriesDataLevelMap $map, AnalysisDimensionGrain $grain, StatisticsPeriodBounds $bounds, array $withCases): array
    {
        $complete = [];
        $partial = [];
        foreach ($this->periods($map, $grain->chronological(), $bounds) as $period) {
            $bucket = ExplorerChronologicalAxis::seasonalKey($period);
            $level = $this->periodLevel($map, $grain->chronological(), $period, $bounds, false);
            $complete[$bucket] = ($complete[$bucket] ?? 0) + (TimeSeriesDataLevel::Complete === $level ? 1 : 0);
            $partial[$bucket] = ($partial[$bucket] ?? false) || TimeSeriesDataLevel::Partial === $level;
        }
        $years = [] === $complete ? 0 : max($complete);

        $levels = [];
        foreach ($withCases as $bucket => $hasCases) {
            $isPartial = $partial[$bucket] ?? false;
            $completeYears = $complete[$bucket] ?? 0;
            $levels[$bucket] = match (true) {
                !$hasCases && !$isPartial && 0 === $completeYears => TimeSeriesDataLevel::Missing,
                $isPartial, $completeYears < $years && '53' !== (string) $bucket => TimeSeriesDataLevel::Partial,
                default => TimeSeriesDataLevel::Complete,
            };
        }

        return $levels;
    }

    /**
     * The years of the selection with data, for example `2016–2019, 2021`.
     */
    private function yearsWithData(TimeSeriesDataLevelMap $map, StatisticsPeriodBounds $bounds): ?string
    {
        $ranges = [];
        foreach ($this->periods($map, AnalysisDimensionGrain::Year, $bounds) as $year) {
            if (TimeSeriesDataLevel::Missing === $this->periodLevel($map, AnalysisDimensionGrain::Year, $year, $bounds, false)) {
                continue;
            }
            $range = array_pop($ranges);
            if (null !== $range && $range[1] + 1 === (int) $year) {
                $ranges[] = [$range[0], (int) $year];
                continue;
            }
            if (null !== $range) {
                $ranges[] = $range;
            }
            $ranges[] = [(int) $year, (int) $year];
        }

        return [] === $ranges ? null : implode(', ', array_map(static fn (array $range): string => $range[0] === $range[1] ? (string) $range[0] : $range[0].'–'.$range[1], $ranges));
    }

    /**
     * The periods of the selection from the first day with data, at the latest the running period.
     *
     * @return list<string>
     */
    private function periods(TimeSeriesDataLevelMap $map, AnalysisDimensionGrain $grain, StatisticsPeriodBounds $bounds): array
    {
        $firstDay = $map->firstDay();

        return $firstDay instanceof \DateTimeImmutable
            ? ExplorerChronologicalAxis::keys($grain, $bounds, [ExplorerChronologicalAxis::keyOf($grain, max($firstDay, $bounds->from ?? $firstDay))], $this->clock->now())
            : [];
    }

    private function periodLevel(TimeSeriesDataLevelMap $map, AnalysisDimensionGrain $grain, string $period, StatisticsPeriodBounds $bounds, bool $hasCases): TimeSeriesDataLevel
    {
        $now = $this->clock->now();
        $end = min($bounds->toExclusive ?? $now, $now);
        $first = ExplorerChronologicalAxis::firstDay($grain, $period);
        $next = ExplorerChronologicalAxis::next($grain, $first);
        $from = max($first, $bounds->from ?? $first);
        $level = $map->levelBetween($from->setTime(0, 0), min($next, $end)->modify('-1 microsecond')->setTime(0, 0));

        return match (true) {
            !$hasCases && TimeSeriesDataLevel::Missing === $level => TimeSeriesDataLevel::Missing,
            $from > $first, $next > $end, TimeSeriesDataLevel::Partial === $level => TimeSeriesDataLevel::Partial,
            default => TimeSeriesDataLevel::Complete,
        };
    }

    private function hasCases(AnalysisResultRow $row, AnalysisRunResult $result): bool
    {
        return null !== $result->suppressedLabel($row->bucket, $row->seriesKey)
            || array_any($row->metricValues, static fn (int|float|null $value): bool => null !== $value && 0.0 !== (float) $value);
    }
}
