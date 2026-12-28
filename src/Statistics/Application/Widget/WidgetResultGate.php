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
use App\Statistics\Contract\Widget\RankingResult;
use App\Statistics\Contract\Widget\StatisticResult;
use App\Statistics\Contract\Widget\StatisticsWidget;
use App\Statistics\Contract\Widget\WidgetForm;
use App\Statistics\Contract\Widget\WidgetQuery;
use App\Statistics\Contract\Widget\WidgetResultInterface;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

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
            WidgetForm::Distribution === $widget->form && $result instanceof DistributionResult,
            WidgetForm::Ranking === $widget->form && $result instanceof RankingResult => self::distribution($widget, $result, $query, $ownHospitalIds),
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
    private static function distribution(StatisticsWidget $widget, DistributionResult|RankingResult $result, WidgetQuery $query, ?array $ownHospitalIds): ?ReleasedDistribution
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
                $row['key'],
                $row['label'],
                $row['rank'],
                $isHidden ? null : $row['cases'],
                $isHidden || 0 === $total ? null : 100 * $row['cases'] / $total,
                $reason,
            );
        }

        return new ReleasedDistribution($released, $total, self::hospitals($result->casesByHospital));
    }

    /**
     * The rows to display: the declared buckets in their order. A ranking puts its values and the added up rest before
     * them. The rest is added up before the cell rule, which therefore judges it as one cell.
     *
     * @return list<array{key: string|null, label: TranslatableInterface, rank: int|null, cases: int, hospitalIds: list<int>}>
     */
    private static function rows(StatisticsWidget $widget, DistributionResult|RankingResult $result): array
    {
        $declared = array_map(static fn (FactBucket $bucket): array => self::row($bucket->key, $bucket->label, $result), $widget->buckets);
        if ($result instanceof DistributionResult) {
            return $declared;
        }

        $values = [];
        foreach (array_diff_key($result->labels, array_flip(self::declaredKeys($widget))) as $key => $label) {
            $row = self::row((string) $key, $label, $result);
            if ($row['cases'] > 0) {
                $values[] = $row;
            }
        }
        usort($values, static fn (array $a, array $b): int => [$b['cases'], $a['key']] <=> [$a['cases'], $b['key']]);

        $ranking = [];
        foreach (\array_slice($values, 0, $widget->limit) as $index => $row) {
            $row['rank'] = $index + 1;
            $ranking[] = $row;
        }

        $rest = null === $widget->limit ? [] : \array_slice($values, $widget->limit);
        if ([] !== $rest) {
            $ranking[] = [
                'key' => null,
                'label' => new TranslatableMessage('stats.widget.other', [], 'statistics'),
                'rank' => null,
                'cases' => array_sum(array_column($rest, 'cases')),
                'hospitalIds' => array_values(array_unique(array_merge(...array_column($rest, 'hospitalIds')))),
            ];
        }

        return [...$ranking, ...$declared];
    }

    /**
     * @return array{key: string, label: TranslatableInterface, rank: null, cases: int, hospitalIds: list<int>}
     */
    private static function row(string $key, TranslatableInterface $label, DistributionResult|RankingResult $result): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'rank' => null,
            'cases' => $result->buckets[$key]['cases'] ?? 0,
            'hospitalIds' => $result->buckets[$key]['hospitalIds'] ?? [],
        ];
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

    private static function assertPartition(StatisticsWidget $widget, DistributionResult|RankingResult $result): void
    {
        self::assertKnownBuckets($widget, array_keys($result instanceof RankingResult ? array_diff_key($result->buckets, $result->labels) : $result->buckets));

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
     * @param list<int|string> $keys
     */
    private static function assertKnownBuckets(StatisticsWidget $widget, array $keys): void
    {
        $unknown = array_diff($keys, self::declaredKeys($widget));
        if ([] !== $unknown) {
            throw self::invalid($widget, \sprintf('the bucket "%s" is not declared', reset($unknown)));
        }
    }

    /**
     * @return list<string>
     */
    private static function declaredKeys(StatisticsWidget $widget): array
    {
        return array_map(static fn (FactBucket $bucket): string => $bucket->key, $widget->buckets);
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
