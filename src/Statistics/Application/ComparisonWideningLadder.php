<?php

declare(strict_types=1);

namespace App\Statistics\Application;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;

/**
 * Wider scope and period choices to offer when a result is withheld by {@see ComparisonPrivacyRule} (#1857).
 *
 * Period: month → quarter → year → all time; the last 12 months → all time. Scope: hospital or dispatch area → its
 * state → all hospitals; state, cohort or own hospitals → all hospitals. Candidates are ordered by the number of steps
 * (smallest change first); on a tie the period is widened before the scope.
 */
final class ComparisonWideningLadder
{
    /**
     * @param ?int $parentStateId state of the dispatch area or hospital in scope, if known
     *
     * @return list<StatisticsFilter>
     */
    public static function candidates(StatisticsFilter $filter, ?int $parentStateId = null, bool $widenPeriod = true): array
    {
        $scopes = self::scopeSteps($filter, $parentStateId);
        $periods = $widenPeriod ? self::periodSteps($filter) : [];

        $steps = [];
        foreach (array_keys([null, ...$scopes]) as $scopeLevel) {
            foreach (array_keys([null, ...$periods]) as $periodLevel) {
                if (0 === $scopeLevel + $periodLevel) {
                    continue;
                }
                $steps[] = [$scopeLevel, $periodLevel];
            }
        }

        usort($steps, static fn (array $a, array $b): int => [$a[0] + $a[1], $a[0]] <=> [$b[0] + $b[1], $b[0]]);

        return array_map(
            static fn (array $step): StatisticsFilter => self::combine(
                0 === $step[0] ? $filter : $scopes[$step[0] - 1],
                0 === $step[1] ? $filter : $periods[$step[1] - 1],
            ),
            $steps,
        );
    }

    /**
     * @return list<StatisticsFilter> scope-only variants, narrowest first
     */
    private static function scopeSteps(StatisticsFilter $filter, ?int $parentStateId): array
    {
        $steps = [];
        $regional = \in_array($filter->scope, [StatisticsFilterScope::DispatchArea, StatisticsFilterScope::Hospital], true);
        if ($regional && null !== $parentStateId) {
            $steps[] = self::withScope($filter, StatisticsFilterScope::State, $parentStateId);
        }
        if (StatisticsFilterScope::Public !== $filter->scope) {
            $steps[] = self::withScope($filter, StatisticsFilterScope::Public, null);
        }

        return $steps;
    }

    /**
     * @return list<StatisticsFilter> period-only variants, narrowest first
     */
    private static function periodSteps(StatisticsFilter $filter): array
    {
        $year = $filter->referenceYear;
        $quarter = null !== $filter->referenceMonth ? intdiv($filter->referenceMonth - 1, 3) + 1 : $filter->referenceQuarter;

        $periods = match ($filter->period) {
            StatisticsFilterPeriod::Month => [
                [StatisticsFilterPeriod::Quarter, $year, $quarter],
                [StatisticsFilterPeriod::Year, $year, null],
                [StatisticsFilterPeriod::AllTime, null, null],
            ],
            StatisticsFilterPeriod::Quarter => [
                [StatisticsFilterPeriod::Year, $year, null],
                [StatisticsFilterPeriod::AllTime, null, null],
            ],
            StatisticsFilterPeriod::Year, StatisticsFilterPeriod::Last12Months => [
                [StatisticsFilterPeriod::AllTime, null, null],
            ],
            StatisticsFilterPeriod::AllTime => [],
        };

        return array_map(
            static fn (array $period): StatisticsFilter => new StatisticsFilter(
                $filter->scope,
                $filter->hospitalId,
                $filter->cohortType,
                $period[0],
                $period[1],
                null,
                $period[2],
                stateId: $filter->stateId,
                dispatchAreaId: $filter->dispatchAreaId,
            ),
            $periods,
        );
    }

    private static function withScope(StatisticsFilter $filter, StatisticsFilterScope $scope, ?int $stateId): StatisticsFilter
    {
        return new StatisticsFilter(
            $scope,
            null,
            null,
            $filter->period,
            $filter->referenceYear,
            $filter->referenceMonth,
            $filter->referenceQuarter,
            stateId: $stateId,
        );
    }

    private static function combine(StatisticsFilter $scope, StatisticsFilter $period): StatisticsFilter
    {
        return new StatisticsFilter(
            $scope->scope,
            $scope->hospitalId,
            $scope->cohortType,
            $period->period,
            $period->referenceYear,
            $period->referenceMonth,
            $period->referenceQuarter,
            stateId: $scope->stateId,
            dispatchAreaId: $scope->dispatchAreaId,
        );
    }
}
