<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisRunResult;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevel;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevels;
use App\Statistics\Application\TimeSeries\TimeSeriesGrain;
use App\User\Domain\Entity\User;
use Psr\Clock\ClockInterface;

/**
 * The data level of each period of a chronological row axis (#2997). A period without data has no value. A period is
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
        $grain = $query->rowAxis->resolvedGrain();
        if ([] === $result->rows || !$query->rowAxis->isTemporalPrimary() || !$grain->isChronological()) {
            return $result;
        }

        $map = $this->dataLevels->forScope($query->scopeCriteria, TimeSeriesGrain::Day, $this->viewer->context($user));
        $now = $this->clock->now();
        $end = min($query->periodBounds->toExclusive ?? $now, $now);

        /** @var array<array-key, bool> $withCases PHP turns numeric buckets such as 202412 into integer keys */
        $withCases = [];
        foreach ($result->rows as $row) {
            $withCases[$row->bucket] = ($withCases[$row->bucket] ?? false) || $this->hasCases($row, $result);
        }

        $levels = [];
        foreach ($withCases as $bucket => $hasCases) {
            $first = ExplorerChronologicalAxis::firstDay($grain, (string) $bucket);
            $next = ExplorerChronologicalAxis::next($grain, $first);
            $from = max($first, $query->periodBounds->from ?? $first);
            $level = $map->levelBetween($from->setTime(0, 0), min($next, $end)->modify('-1 microsecond')->setTime(0, 0));

            $levels[$bucket] = match (true) {
                !$hasCases && TimeSeriesDataLevel::Missing === $level => TimeSeriesDataLevel::Missing,
                $from > $first, $next > $end, TimeSeriesDataLevel::Partial === $level => TimeSeriesDataLevel::Partial,
                default => TimeSeriesDataLevel::Complete,
            };
        }

        $noValues = array_fill_keys(array_map(static fn (AnalysisMetricKey $metricKey): string => $metricKey->value, $result->metricKeys), null);

        return $result->withDataLevels(
            array_map(static fn (AnalysisResultRow $row): AnalysisResultRow => TimeSeriesDataLevel::Missing === $levels[$row->bucket]
                ? new AnalysisResultRow($row->bucket, $row->bucketLabel, $row->seriesKey, $row->seriesLabel, $noValues)
                : $row, $result->rows),
            $levels,
        );
    }

    private function hasCases(AnalysisResultRow $row, AnalysisRunResult $result): bool
    {
        return null !== $result->suppressedLabel($row->bucket, $row->seriesKey)
            || array_any($row->metricValues, static fn (int|float|null $value): bool => null !== $value && 0.0 !== (float) $value);
    }
}
