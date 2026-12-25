<?php

declare(strict_types=1);

namespace App\Statistics\Application\Widget;

use App\Statistics\Application\CellSuppression\CellSuppression;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\ComparisonPrivacyRule;
use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\StatisticsPolicy;
use App\Statistics\Contract\Widget\DistributionResult;
use App\Statistics\Contract\Widget\FigureResult;
use App\Statistics\Contract\Widget\GroupedStatisticResult;
use App\Statistics\Contract\Widget\StatisticResult;
use App\Statistics\Contract\Widget\StatisticsWidget;
use App\Statistics\Contract\Widget\WidgetForm;
use App\Statistics\Contract\Widget\WidgetQuery;
use App\Statistics\Contract\Widget\WidgetResultInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Applies the privacy rules to the result of a plugin widget (ADR 059, "Privacy") and computes the shares. It can only
 * check the counts the plugin supplies; it does not know whether they are correct.
 */
final class WidgetResultGate
{
    /**
     * The caller has checked the policy of the widget before. With `OwnHospitals` the viewer therefore holds every
     * permission for all hospitals of the query, and the figures are exact.
     *
     * @param list<int>|null $ownHospitalIds the viewer's own hospitals; null for viewers who see every figure
     *
     * @return ReleasedResultInterface|null null when the privacy rules withhold the whole result
     *
     * @throws \UnexpectedValueException when the result breaks the contract, so that it cannot be checked
     */
    public static function release(StatisticsWidget $widget, WidgetResultInterface $result, WidgetQuery $query, ?array $ownHospitalIds): ?ReleasedResultInterface
    {
        if (StatisticsPolicy::OwnHospitals === $widget->policy) {
            if (null === $query->hospitalIds) {
                throw self::invalid($widget, 'the policy "own_hospitals" needs the hospitals of the scope');
            }
            $ownHospitalIds = null;
        }

        return match (true) {
            WidgetForm::Figure === $widget->form && $result instanceof FigureResult => self::figure($widget, $result, $query, $ownHospitalIds),
            WidgetForm::Distribution === $widget->form && $result instanceof DistributionResult => self::distribution($widget, $result, $query, $ownHospitalIds),
            WidgetForm::Statistic === $widget->form && $result instanceof StatisticResult => self::statistic($widget, $result, $query, $ownHospitalIds),
            WidgetForm::GroupedStatistic === $widget->form && $result instanceof GroupedStatisticResult => self::groupedStatistic($widget, $result, $query, $ownHospitalIds),
            default => throw self::invalid($widget, \sprintf('%s does not match the form "%s"', $result::class, $widget->form->value)),
        };
    }

    /**
     * @param list<int>|null $ownHospitalIds
     */
    private static function figure(StatisticsWidget $widget, FigureResult $result, WidgetQuery $query, ?array $ownHospitalIds): ?ReleasedFigure
    {
        if (!self::isBaseShown($widget, $result->casesByHospital, $result->allCasesByHospital, $query, $ownHospitalIds)) {
            return null;
        }

        $cases = array_sum($result->casesByHospital);

        return new ReleasedFigure(0 === $cases ? null : $result->value, $cases, self::hospitals($result->casesByHospital));
    }

    /**
     * @param list<int>|null $ownHospitalIds
     */
    private static function statistic(StatisticsWidget $widget, StatisticResult $result, WidgetQuery $query, ?array $ownHospitalIds): ?ReleasedStatistic
    {
        return self::isBaseShown($widget, $result->observationsByHospital, $result->allObservationsByHospital, $query, $ownHospitalIds)
            ? self::releasedStatistic($widget, $result)
            : null;
    }

    /**
     * @param list<int>|null $ownHospitalIds
     */
    private static function groupedStatistic(StatisticsWidget $widget, GroupedStatisticResult $result, WidgetQuery $query, ?array $ownHospitalIds): ?ReleasedGroupedStatistic
    {
        self::assertKnownBuckets($widget, array_keys($result->statistics));

        $cells = [];
        $observationsByHospital = [];
        foreach ($widget->buckets as $bucket) {
            $observations = ($result->statistics[$bucket->key] ?? null)->observationsByHospital ?? [];
            self::assertCounts($widget, $observations, $query);
            foreach ($observations as $hospitalId => $count) {
                $observationsByHospital[$hospitalId] = ($observationsByHospital[$hospitalId] ?? 0) + $count;
            }
            $cells[$bucket->key] = ['cases' => array_sum($observations), 'hospitalIds' => array_keys(array_filter($observations))];
        }

        if (!self::isBaseShown($widget, $observationsByHospital, $result->allObservationsByHospital, $query, $ownHospitalIds)) {
            return null;
        }

        // The numbers of observations add up to the shown total, so they are one partition.
        $hidden = null === $ownHospitalIds ? [] : CellSuppression::partition($cells, $ownHospitalIds);
        $groups = [];
        foreach ($widget->buckets as $bucket) {
            $reason = $hidden[$bucket->key] ?? null;
            $statistic = $result->statistics[$bucket->key] ?? new StatisticResult(null, null, null, []);
            $groups[] = new ReleasedStatisticGroup(
                $bucket->key,
                $bucket->label,
                $reason instanceof CellSuppressionReason ? null : self::releasedStatistic($widget, $statistic),
                $reason,
            );
        }

        return new ReleasedGroupedStatistic($groups, array_sum($observationsByHospital), self::hospitals($observationsByHospital));
    }

    /**
     * @param list<int>|null $ownHospitalIds
     */
    private static function distribution(StatisticsWidget $widget, DistributionResult $result, WidgetQuery $query, ?array $ownHospitalIds): ?ReleasedDistribution
    {
        self::assertCounts($widget, $result->casesByHospital, $query);
        self::assertPartition($widget, $result);
        if (!self::isBaseShown($widget, $result->casesByHospital, $result->allCasesByHospital, $query, $ownHospitalIds)) {
            return null;
        }

        $total = array_sum($result->casesByHospital);
        $rows = self::rows($widget, $result);
        $hidden = null === $ownHospitalIds ? [] : CellSuppression::partition(
            array_map(static fn (array $row): array => ['cases' => $row['cases'], 'hospitalIds' => $row['hospitalIds']], $rows),
            $ownHospitalIds,
        );

        $released = [];
        foreach ($rows as $index => $row) {
            $reason = $hidden[$index] ?? null;
            $isHidden = $reason instanceof CellSuppressionReason;
            $released[] = new ReleasedDistributionRow(
                $row['bucket']?->key,
                $row['bucket']->label ?? new TranslatableMessage('stats.widget.other', [], 'statistics'),
                $row['rank'],
                $isHidden ? null : $row['cases'],
                $isHidden || 0 === $total ? null : 100 * $row['cases'] / $total,
                $reason,
            );
        }

        return new ReleasedDistribution($released, $total, self::hospitals($result->casesByHospital));
    }

    /**
     * The rows to display: all buckets in their declared order, or with a limit the ranking, the added up rest and the
     * unranked buckets. The rest is added up before the cell rule, which therefore judges it as one cell.
     *
     * @return list<array{bucket: FactBucket|null, rank: int|null, cases: int, hospitalIds: list<int>}>
     */
    private static function rows(StatisticsWidget $widget, DistributionResult $result): array
    {
        $rows = array_map(static fn (FactBucket $bucket): array => [
            'bucket' => $bucket,
            'rank' => null,
            'cases' => $result->buckets[$bucket->key]['cases'] ?? 0,
            'hospitalIds' => $result->buckets[$bucket->key]['hospitalIds'] ?? [],
        ], $widget->buckets);
        if (null === $widget->limit) {
            return $rows;
        }

        $unranked = array_filter($rows, static fn (array $row): bool => \in_array($row['bucket']->key, $widget->unranked, true));
        $ranked = array_filter(array_diff_key($rows, $unranked), static fn (array $row): bool => $row['cases'] > 0);
        usort($ranked, static fn (array $a, array $b): int => $b['cases'] <=> $a['cases']);

        $ranking = [];
        foreach (\array_slice($ranked, 0, $widget->limit) as $index => $row) {
            $row['rank'] = $index + 1;
            $ranking[] = $row;
        }

        $rest = \array_slice($ranked, $widget->limit);
        if ([] !== $rest) {
            $ranking[] = [
                'bucket' => null,
                'rank' => null,
                'cases' => array_sum(array_column($rest, 'cases')),
                'hospitalIds' => array_values(array_unique(array_merge(...array_column($rest, 'hospitalIds')))),
            ];
        }

        return [...$ranking, ...array_values($unranked)];
    }

    private static function releasedStatistic(StatisticsWidget $widget, StatisticResult $result): ReleasedStatistic
    {
        $observations = array_sum($result->observationsByHospital);
        $hospitals = self::hospitals($result->observationsByHospital);
        if (0 === $observations) {
            return new ReleasedStatistic(null, null, null, [], 0, 0);
        }
        if (null === $result->median) {
            throw self::invalid($widget, 'a statistic with observations has no median');
        }

        return 1 === $observations
            ? new ReleasedStatistic($result->median, null, null, [], 1, $hospitals)
            : new ReleasedStatistic($result->median, $result->q1, $result->q3, $result->percentiles, $observations, $hospitals);
    }

    /**
     * Judges the whole result: the comparison rule with the remainder check (ADR 058) and the cell rule for its total.
     *
     * @param array<int, int>      $inScope
     * @param array<int, int>|null $inAllAssignments
     * @param list<int>|null       $ownHospitalIds
     */
    private static function isBaseShown(StatisticsWidget $widget, array $inScope, ?array $inAllAssignments, WidgetQuery $query, ?array $ownHospitalIds): bool
    {
        self::assertCounts($widget, $inScope, $query);
        if (StatisticsPolicy::Shared !== $widget->policy) {
            return true;
        }
        if (null === $inAllAssignments) {
            throw self::invalid($widget, 'the policy "shared" needs the counts per hospital in all assignments');
        }

        $counts = [];
        foreach (array_keys($inScope + $inAllAssignments) as $hospitalId) {
            $counts[$hospitalId] = ['scope' => $inScope[$hospitalId] ?? 0, 'all' => $inAllAssignments[$hospitalId] ?? 0];
            if ($counts[$hospitalId]['scope'] > $counts[$hospitalId]['all']) {
                throw self::invalid($widget, 'a hospital has more cases in the scope than in all assignments');
            }
        }

        return null === $ownHospitalIds
            || (true === ComparisonPrivacyRule::isShownWithRemainder($counts, $ownHospitalIds)
                && !CellSuppression::reason(array_sum($inScope), array_keys(array_filter($inScope)), $ownHospitalIds) instanceof CellSuppressionReason);
    }

    /**
     * @param array<int, int> $countsByHospital
     */
    private static function assertCounts(StatisticsWidget $widget, array $countsByHospital, WidgetQuery $query): void
    {
        if (array_any($countsByHospital, static fn (int $count): bool => $count < 0)) {
            throw self::invalid($widget, 'a count is negative');
        }
        if (null !== $query->hospitalIds && [] !== array_diff(array_keys(array_filter($countsByHospital)), $query->hospitalIds)) {
            throw self::invalid($widget, 'the result contains a hospital outside the scope');
        }
    }

    private static function assertPartition(StatisticsWidget $widget, DistributionResult $result): void
    {
        self::assertKnownBuckets($widget, array_keys($result->buckets));

        $contributing = array_keys(array_filter($result->casesByHospital));
        foreach ($result->buckets as $key => $bucket) {
            if ($bucket['cases'] < 0) {
                throw self::invalid($widget, 'a count is negative');
            }
            if ([] !== array_diff($bucket['hospitalIds'], $contributing) || ($bucket['cases'] > 0 && [] === $bucket['hospitalIds'])) {
                throw self::invalid($widget, \sprintf('the hospitals of the bucket "%s" do not match the cases per hospital', $key));
            }
        }
        if (array_sum(array_column($result->buckets, 'cases')) !== array_sum($result->casesByHospital)) {
            throw self::invalid($widget, 'the buckets do not add up to the cases per hospital');
        }
    }

    /**
     * @param list<string> $keys
     */
    private static function assertKnownBuckets(StatisticsWidget $widget, array $keys): void
    {
        $unknown = array_diff($keys, array_map(static fn (FactBucket $bucket): string => $bucket->key, $widget->buckets));
        if ([] !== $unknown) {
            throw self::invalid($widget, \sprintf('the bucket "%s" is not declared', reset($unknown)));
        }
    }

    /**
     * @param array<int, int> $countsByHospital
     */
    private static function hospitals(array $countsByHospital): int
    {
        return \count(array_filter($countsByHospital));
    }

    private static function invalid(StatisticsWidget $widget, string $problem): \UnexpectedValueException
    {
        return new \UnexpectedValueException(\sprintf('Statistics widget "%s": %s.', $widget->key, $problem));
    }
}
