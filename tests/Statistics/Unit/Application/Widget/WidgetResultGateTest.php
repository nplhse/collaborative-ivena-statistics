<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Widget;

use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\Widget\ReleasedDistribution;
use App\Statistics\Application\Widget\ReleasedDistributionRow;
use App\Statistics\Application\Widget\ReleasedFigure;
use App\Statistics\Application\Widget\ReleasedGroupedStatistic;
use App\Statistics\Application\Widget\ReleasedStatistic;
use App\Statistics\Application\Widget\ReleasedStatisticGroup;
use App\Statistics\Application\Widget\WidgetResultGate;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The privacy rules for widget results (ADR 059, "Privacy"). The viewer's own hospital is 1, all others are foreign.
 */
final class WidgetResultGateTest extends TestCase
{
    private const array OWN = [1];

    /** Every hospital has far more cases in all assignments than in the scopes below, so the remainder check passes. */
    private const array ALL = [1 => 1000, 2 => 1000, 3 => 1000, 4 => 1000];

    public function testFiguresOfOwnHospitalsAreExactDownToOneCase(): void
    {
        $widget = $this->widget(WidgetForm::Figure, StatisticsPolicy::OwnHospitals);

        // Hospital 2 is not in the viewer's list of own hospitals, but the policy was checked for the whole scope.
        self::assertEquals(
            new ReleasedFigure(47.5, 1, 1),
            WidgetResultGate::release($widget, new FigureResult(47.5, [1 => 0, 2 => 1]), $this->query([1, 2]), self::OWN),
        );
    }

    public function testAFigureWithoutCasesHasNoValue(): void
    {
        $widget = $this->widget(WidgetForm::Figure, StatisticsPolicy::OwnHospitals);

        self::assertEquals(new ReleasedFigure(null, 0, 0), WidgetResultGate::release($widget, new FigureResult(0, [1 => 0]), $this->query([1]), self::OWN));
    }

    /**
     * @param array<int, int> $cases
     * @param array<int, int> $all
     */
    #[DataProvider('provideSharedResults')]
    public function testASharedResultPassesTheRulesForOtherHospitals(bool $shown, array $cases, array $all): void
    {
        $widget = $this->widget(WidgetForm::Figure);
        $result = new FigureResult(47, $cases, $all);

        self::assertSame($shown, WidgetResultGate::release($widget, $result, $this->query(), self::OWN) instanceof ReleasedFigure);
        self::assertInstanceOf(ReleasedFigure::class, WidgetResultGate::release($widget, $result, $this->query(), null), 'An administrator sees every result.');
    }

    /**
     * @return iterable<string, array{bool, array<int, int>, array<int, int>}>
     */
    public static function provideSharedResults(): iterable
    {
        yield 'three hospitals' => [true, [1 => 10, 2 => 10, 3 => 10], self::ALL];
        yield 'own hospital only' => [true, [1 => 1], self::ALL];
        yield 'one foreign hospital' => [false, [1 => 10, 2 => 10], self::ALL];
        yield 'fewer than ten cases' => [false, [1 => 3, 2 => 3, 3 => 3], self::ALL];
        yield 'one foreign hospital holds 90 % of the foreign cases' => [false, [1 => 10, 2 => 90, 3 => 10], self::ALL];
        yield 'the remainder is one foreign hospital' => [false, [1 => 10, 2 => 10, 3 => 10], [1 => 10, 2 => 10, 3 => 10, 4 => 50]];
    }

    public function testADistributionKeepsTheDeclaredOrderAndGetsShares(): void
    {
        $widget = $this->widget(WidgetForm::Distribution, StatisticsPolicy::OwnHospitals, ['red', 'green', 'blue']);
        $result = new DistributionResult([
            'green' => ['cases' => 3, 'hospitalIds' => [1]],
            'red' => ['cases' => 1, 'hospitalIds' => [1]],
        ], [1 => 4]);

        $released = $this->distribution($widget, $result, $this->query([1]));

        self::assertSame([
            ['red', null, 1, 25.0, null],
            ['green', null, 3, 75.0, null],
            ['blue', null, 0, 0.0, null],
        ], $this->rows($released));
        self::assertSame(4, $released->cases);
        self::assertFalse($released->hasHiddenValues());
    }

    public function testAHiddenBucketStaysInTheDenominatorAndGetsAComplement(): void
    {
        $widget = $this->widget(WidgetForm::Distribution, StatisticsPolicy::Shared, ['red', 'green', 'blue']);
        $result = new DistributionResult([
            'red' => ['cases' => 6, 'hospitalIds' => [1, 2, 3]],
            'green' => ['cases' => 60, 'hospitalIds' => [1, 2, 3]],
            'blue' => ['cases' => 54, 'hospitalIds' => [1, 2, 3]],
        ], [1 => 40, 2 => 40, 3 => 40], self::ALL);

        $released = $this->distribution($widget, $result, $this->query());

        // 120 - 60 = 66 must not lead to the 6, so the smallest shown bucket is hidden as well.
        self::assertSame([
            ['red', null, null, null, CellSuppressionReason::Cases],
            ['green', null, 60, 50.0, null],
            ['blue', null, null, null, CellSuppressionReason::Complementary],
        ], $this->rows($released));
        self::assertSame(120, $released->cases);
        self::assertTrue($released->hasHiddenValues());
    }

    public function testARankingSortsTheValuesAndAddsUpTheRest(): void
    {
        $result = $this->ranking([
            'a' => ['cases' => 10, 'hospitalIds' => [1]],
            'c' => ['cases' => 20, 'hospitalIds' => [1]],
            'b' => ['cases' => 20, 'hospitalIds' => [1]],
            '7' => ['cases' => 5, 'hospitalIds' => [1]],
            'd' => ['cases' => 20, 'hospitalIds' => [1]],
            'missing' => ['cases' => 25, 'hospitalIds' => [1]],
        ], [1 => 100]);

        $released = $this->distribution($this->rankingWidget(StatisticsPolicy::OwnHospitals, 2, ['missing', 'never']), $result, $this->query([1]));

        self::assertSame([
            ['b', 1, 20, 20.0, null],
            ['c', 2, 20, 20.0, null],
            [null, null, 35, 35.0, null],
            ['missing', null, 25, 25.0, null],
            ['never', null, 0, 0.0, null],
        ], $this->rows($released), 'Equal values follow their key; the declared buckets have no rank.');
        self::assertEquals(new TranslatableMessage('name b'), $released->rows[0]->label);
    }

    public function testARankingWithinTheLimitHasNoRest(): void
    {
        $result = $this->ranking(['7' => ['cases' => 4, 'hospitalIds' => [1]]], [1 => 4]);

        self::assertSame([['7', 1, 4, 100.0, null]], $this->rows($this->distribution($this->rankingWidget(StatisticsPolicy::OwnHospitals, 2), $result, $this->query([1]))));
    }

    public function testTheRestOfARankingIsJudgedAsOneCell(): void
    {
        $widget = $this->rankingWidget(StatisticsPolicy::Shared, 2);
        $buckets = [
            'a' => ['cases' => 60, 'hospitalIds' => [1, 2, 3]],
            'b' => ['cases' => 30, 'hospitalIds' => [1, 2, 3]],
            'c' => ['cases' => 6, 'hospitalIds' => [1, 2]],
        ];

        // 6 + 4 = 10 cases of three hospitals may be shown.
        $shown = $this->ranking([...$buckets, 'd' => ['cases' => 4, 'hospitalIds' => [3]]], [1 => 40, 2 => 30, 3 => 30], self::ALL);
        self::assertSame([
            ['a', 1, 60, 60.0, null],
            ['b', 2, 30, 30.0, null],
            [null, null, 10, 10.0, null],
        ], $this->rows($this->distribution($widget, $shown, $this->query())));

        // 6 + 3 = 9 cases may not, and the smallest shown row protects them.
        $hidden = $this->ranking([...$buckets, 'd' => ['cases' => 3, 'hospitalIds' => [3]]], [1 => 40, 2 => 30, 3 => 29], self::ALL);
        self::assertSame(
            [null, CellSuppressionReason::Complementary, CellSuppressionReason::Cases],
            array_map(static fn (ReleasedDistributionRow $row): ?CellSuppressionReason => $row->hidden, $this->distribution($widget, $hidden, $this->query())->rows),
        );
    }

    public function testAStatisticDependsOnItsObservations(): void
    {
        $widget = $this->widget(WidgetForm::Statistic, StatisticsPolicy::OwnHospitals);
        $release = fn (StatisticResult $result): mixed => WidgetResultGate::release($widget, $result, $this->query([1]), self::OWN);

        self::assertEquals(new ReleasedStatistic(null, null, null, [], 0, 0), $release(new StatisticResult(null, null, null, [1 => 0])));
        self::assertEquals(new ReleasedStatistic(38.0, null, null, [], 1, 1), $release(new StatisticResult(38.0, 38.0, 38.0, [1 => 1], [90 => 38.0])));
        self::assertEquals(
            new ReleasedStatistic(38.0, 17.0, 74.0, [90 => 120.0], 2, 1),
            $release(new StatisticResult(38.0, 17.0, 74.0, [1 => 2], [90 => 120.0])),
        );
    }

    public function testEveryGroupOfAStatisticIsJudgedOnItsOwn(): void
    {
        $widget = $this->widget(WidgetForm::GroupedStatistic, StatisticsPolicy::Shared, ['red', 'orange', 'green', 'blue']);
        $result = new GroupedStatisticResult([
            'red' => new StatisticResult(10.0, 5.0, 20.0, [1 => 2, 2 => 2, 3 => 2]),
            'orange' => new StatisticResult(20.0, 10.0, 40.0, [1 => 10, 2 => 10, 3 => 10]),
            'green' => new StatisticResult(30.0, 15.0, 60.0, [1 => 20, 2 => 20, 3 => 20]),
        ], self::ALL);

        $released = WidgetResultGate::release($widget, $result, $this->query(), self::OWN);

        self::assertInstanceOf(ReleasedGroupedStatistic::class, $released);
        self::assertSame([96, 3, true], [$released->observations, $released->hospitals, $released->hasHiddenValues()]);
        self::assertEquals([
            ['red', null, CellSuppressionReason::Cases],
            ['orange', null, CellSuppressionReason::Complementary],
            ['green', new ReleasedStatistic(30.0, 15.0, 60.0, [], 60, 3), null],
            ['blue', new ReleasedStatistic(null, null, null, [], 0, 0), null],
        ], array_map(static fn (ReleasedStatisticGroup $group): array => [$group->key, $group->statistic, $group->hidden], $released->groups));
    }

    public function testAGroupedStatisticIsWithheldAsAWhole(): void
    {
        $widget = $this->widget(WidgetForm::GroupedStatistic, StatisticsPolicy::Shared, ['red']);
        $result = new GroupedStatisticResult(['red' => new StatisticResult(10.0, 5.0, 20.0, [1 => 50, 2 => 50])], self::ALL);

        self::assertNull(WidgetResultGate::release($widget, $result, $this->query(), self::OWN));
    }

    #[DataProvider('provideInvalidResults')]
    public function testAResultThatCannotBeCheckedIsRefused(string $problem, WidgetForm $form, StatisticsPolicy $policy, WidgetResultInterface $result, ?WidgetQuery $query = null): void
    {
        $widget = $this->widget($form, $policy, \in_array($form, [WidgetForm::Distribution, WidgetForm::GroupedStatistic], true) ? ['red', 'green'] : []);

        $this->expectExceptionObject(new \UnexpectedValueException('Statistics widget "stay.test": '.$problem.'.'));

        // An administrator skips the privacy rules, but not these checks.
        WidgetResultGate::release($widget, $result, $query ?? $this->query([1, 2, 3]), null);
    }

    /**
     * @return iterable<string, array{0: string, 1: WidgetForm, 2: StatisticsPolicy, 3: WidgetResultInterface, 4?: WidgetQuery}>
     */
    public static function provideInvalidResults(): iterable
    {
        $own = StatisticsPolicy::OwnHospitals;
        $shared = StatisticsPolicy::Shared;
        $red = static fn (int $cases, int ...$hospitalIds): array => ['red' => ['cases' => $cases, 'hospitalIds' => array_values($hospitalIds)]];

        yield 'other form' => [FigureResult::class.' does not match the form "statistic"', WidgetForm::Statistic, $own, new FigureResult(1, [1 => 1])];
        yield 'own hospitals without a hospital list' => ['the policy "own_hospitals" needs the hospitals of the scope', WidgetForm::Figure, $own, new FigureResult(1, [1 => 1]), new WidgetQuery(null, null, null, null)];
        yield 'hospital outside the scope' => ['the result contains a hospital outside the scope', WidgetForm::Figure, $own, new FigureResult(1, [1 => 1, 9 => 1])];
        yield 'negative count' => ['a count is negative', WidgetForm::Figure, $own, new FigureResult(1, [1 => -1])];
        yield 'no counts in all assignments' => ['the policy "shared" needs the counts per hospital in all assignments', WidgetForm::Figure, $shared, new FigureResult(1, [1 => 1])];
        yield 'more cases than in all assignments' => ['a hospital has more cases in the scope than in all assignments', WidgetForm::Figure, $shared, new FigureResult(1, [1 => 2], [1 => 1])];
        yield 'statistic without a median' => ['a statistic with observations has no median', WidgetForm::Statistic, $own, new StatisticResult(null, null, null, [1 => 5])];
        yield 'unknown bucket' => ['the bucket "black" is not declared', WidgetForm::Distribution, $own, new DistributionResult(['black' => ['cases' => 1, 'hospitalIds' => [1]]], [1 => 1])];
        yield 'ranked value without a name' => ['the bucket "black" is not declared', WidgetForm::Ranking, $own, new RankingResult(['black' => ['cases' => 1, 'hospitalIds' => [1]]], [], [1 => 1])];
        yield 'unknown group' => ['the bucket "black" is not declared', WidgetForm::GroupedStatistic, $own, new GroupedStatisticResult(['black' => new StatisticResult(1.0, null, null, [1 => 1])])];
        yield 'negative bucket' => ['a count is negative', WidgetForm::Distribution, $own, new DistributionResult($red(-1, 1), [1 => 1])];
        yield 'buckets are no partition' => ['the buckets do not add up to the cases per hospital', WidgetForm::Distribution, $own, new DistributionResult($red(4, 1), [1 => 5])];
        yield 'bucket without hospitals' => ['the hospitals of the bucket "red" do not match the cases per hospital', WidgetForm::Distribution, $own, new DistributionResult($red(5), [1 => 5])];
        yield 'bucket with a hospital without cases' => ['the hospitals of the bucket "red" do not match the cases per hospital', WidgetForm::Distribution, $own, new DistributionResult($red(5, 1, 2), [1 => 5])];
    }

    /**
     * @param list<string> $buckets
     */
    private function widget(WidgetForm $form, StatisticsPolicy $policy = StatisticsPolicy::Shared, array $buckets = [], ?int $limit = null): StatisticsWidget
    {
        $label = new TranslatableMessage('label');

        return new StatisticsWidget(
            'stay.test',
            $label,
            $form,
            $policy,
            array_map(static fn (string $bucket): FactBucket => new FactBucket($bucket, $label), $buckets),
            limit: $limit,
        );
    }

    /**
     * @param list<string> $buckets
     */
    private function rankingWidget(StatisticsPolicy $policy, int $limit, array $buckets = []): StatisticsWidget
    {
        return $this->widget(WidgetForm::Ranking, $policy, $buckets, $limit);
    }

    /**
     * Every bucket except "missing" has a name.
     *
     * @param array<array-key, array{cases: int, hospitalIds: list<int>}> $buckets
     * @param array<int, int>                                             $cases
     * @param array<int, int>|null                                        $all
     */
    private function ranking(array $buckets, array $cases, ?array $all = null): RankingResult
    {
        $labels = [];
        foreach (array_keys($buckets) as $key) {
            if ('missing' !== $key) {
                $labels[$key] = new TranslatableMessage('name '.$key);
            }
        }

        return new RankingResult($buckets, $labels, $cases, $all);
    }

    /**
     * @param list<int>|null $hospitalIds
     */
    private function query(?array $hospitalIds = null): WidgetQuery
    {
        return new WidgetQuery($hospitalIds, null, null, null);
    }

    private function distribution(StatisticsWidget $widget, DistributionResult|RankingResult $result, WidgetQuery $query): ReleasedDistribution
    {
        $released = WidgetResultGate::release($widget, $result, $query, self::OWN);
        self::assertInstanceOf(ReleasedDistribution::class, $released);

        return $released;
    }

    /**
     * @return list<array{string|null, int|null, int|null, float|null, CellSuppressionReason|null}>
     */
    private function rows(ReleasedDistribution $distribution): array
    {
        return array_map(
            static fn (ReleasedDistributionRow $row): array => [$row->key, $row->rank, $row->cases, $row->share, $row->hidden],
            $distribution->rows,
        );
    }
}
