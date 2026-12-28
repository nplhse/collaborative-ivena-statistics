<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\UI\Twig\RankingTable;

use App\Shared\Application\Locale\LocaleNumberFormat;
use App\Shared\Application\Locale\ShareFormatter;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\DTO\StatisticWidgetNavigationTarget;
use App\Statistics\Application\Insights\InsightValueRow;
use App\Statistics\Application\TopList\TopListComparisonRow;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use App\Statistics\UI\Twig\RankingTable\RankingTableRankShift;
use App\Statistics\UI\Twig\RankingTable\RankingTableRows;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\IdentityTranslator;

final class RankingTableRowsTest extends TestCase
{
    public function testFromTableWidgetMapsStringCellsAndParallelArrays(): void
    {
        $labelTarget = new StatisticWidgetNavigationTarget('stats.insights.open', 'app_explore_indication_show', ['publicId' => 'acs']);
        $insightTarget = new StatisticWidgetNavigationTarget('stats.insights.open', 'app_stats_insights_show', ['dimension' => 'indications', 'id' => 7]);

        $rows = RankingTableRows::fromTableWidget([
            'headerTranslationKeys' => [
                'stats.top_lists.table.rank',
                'stats.top_lists.table.diagnosis',
                'stats.top_lists.table.count',
                'stats.top_lists.table.share',
            ],
            'rows' => [
                ['1', 'ACS', '120', '12.5%'],
            ],
            'numericColumnStartIndex' => 3,
            'labelRowTargets' => [$labelTarget],
            'insightRowTargets' => [$insightTarget],
            'shareBars' => [12.5],
        ], static fn (StatisticWidgetNavigationTarget $target): string => $target->route.'/'.$target->labelTranslationKey);

        self::assertCount(1, $rows);
        self::assertSame('1', $rows[0]->rank);
        self::assertSame('ACS', $rows[0]->label);
        self::assertSame('120', $rows[0]->count);
        self::assertSame('12.5%', $rows[0]->share);
        self::assertSame('app_explore_indication_show/stats.insights.open', $rows[0]->labelHref);
        self::assertSame(12.5, $rows[0]->shareBar);
        self::assertNotNull($rows[0]->action);
        self::assertSame('app_stats_insights_show/stats.insights.open', $rows[0]->action->href);
        self::assertSame('tabler:chart-bar', $rows[0]->action->icon);
        self::assertSame('stats-top-lists-row-insight', $rows[0]->action->testId);
        self::assertNull($rows[0]->countDelta);
        self::assertNull($rows[0]->rankShift);
    }

    public function testFromTableWidgetRejectsAnalysisPayload(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        RankingTableRows::fromTableWidget([
            'rows' => [['Jan', '10']],
            'monthRowTargets' => [null],
            'summaryStats' => ['meanDisplay' => '1', 'stdDevDisplay' => '0'],
            'footerRow' => ['labelTranslationKey' => 'stats.overview.table.total'],
        ], static fn (): string => '/unused');
    }

    public function testFromInsightValuesFormatsRankCountShareAndExploreAction(): void
    {
        $rows = $this->rows('de')->fromInsightValues([
            new InsightValueRow(
                id: 4,
                label: 'STEMI',
                count: 1200,
                url: '/statistics/insights/indications/4',
                shareDisplay: '12.5%',
                rank: 2,
                contextLabel: 'Cardiology',
                exploreUrl: '/explore/indications/stemi',
            ),
            new InsightValueRow(
                id: 5,
                label: 'Other',
                count: 3,
                url: '/statistics/insights/indications/5',
                shareDisplay: '0.0%',
                rank: 3,
            ),
        ], 'stats-insights-row-explore');

        self::assertSame('2', $rows[0]->rank);
        self::assertSame('1.200', $rows[0]->count);
        self::assertSame('12.5%', $rows[0]->share);
        self::assertSame('Cardiology', $rows[0]->labelContext);
        self::assertSame('/statistics/insights/indications/4', $rows[0]->labelHref);
        self::assertNotNull($rows[0]->action);
        self::assertSame('/explore/indications/stemi', $rows[0]->action->href);
        self::assertSame('tabler:book-2', $rows[0]->action->icon);
        self::assertSame('stats.indication.nav.catalog', $rows[0]->action->labelKey);
        self::assertSame('stats-insights-row-explore', $rows[0]->action->testId);
        self::assertNull($rows[0]->shareBar);
        self::assertNull($rows[1]->action);
    }

    public function testFromInsightValuesDropsMissingRankShareAndExploreUrl(): void
    {
        $rows = $this->rows()->fromInsightValues([
            new InsightValueRow(
                id: 1,
                label: 'Plain',
                count: 0,
                url: '/statistics/insights/indications/1',
                shareDisplay: null,
                rank: null,
                exploreUrl: '',
            ),
        ], 'stats-insights-row-explore');

        self::assertSame('', $rows[0]->rank);
        self::assertSame('0', $rows[0]->count);
        self::assertSame('', $rows[0]->share);
        self::assertNull($rows[0]->labelContext);
        self::assertNull($rows[0]->action);
    }

    public function testFromInsightValuesShowsTheTextOfAHiddenCellInsteadOfItsFigures(): void
    {
        $row = new InsightValueRow(id: 1, label: 'Rare', count: null, url: '/statistics/insights/indications/1', rank: 9, suppressedLabel: '< 10');

        $mapped = $this->rows()->fromInsightValues([$row], 'explore')[0];

        self::assertSame(['9', '< 10', '< 10'], [$mapped->rank, $mapped->count, $mapped->share]);
    }

    public function testFromTableWidgetIgnoresNonTargetsAndNonNumericShares(): void
    {
        $rows = RankingTableRows::fromTableWidget([
            'rows' => [
                [1, 'ACS', 12, 3.5],
                [null, ['nested'], new \stdClass(), true],
            ],
            'labelRowTargets' => 'not-a-list',
            'insightRowTargets' => [null, 'not-a-target'],
            'shareBars' => ['n/a', 4],
        ], static fn (): string => '/unused');

        self::assertSame('1', $rows[0]->rank);
        self::assertSame('ACS', $rows[0]->label);
        self::assertSame('12', $rows[0]->count);
        self::assertSame('3.5', $rows[0]->share);
        self::assertNull($rows[0]->labelHref);
        self::assertNull($rows[0]->shareBar);
        self::assertNull($rows[0]->action);
        self::assertSame('', $rows[1]->rank);
        self::assertSame('', $rows[1]->label);
        self::assertSame('', $rows[1]->count);
        self::assertSame('1', $rows[1]->share);
        self::assertSame(4.0, $rows[1]->shareBar);
    }

    public function testFromTableWidgetTreatsMissingParallelArraysAsEmpty(): void
    {
        $rows = RankingTableRows::fromTableWidget([
            'rows' => [
                ['2', 'Only label'],
            ],
        ], static fn (): string => '/unused');

        self::assertSame('2', $rows[0]->rank);
        self::assertSame('Only label', $rows[0]->label);
        self::assertSame('', $rows[0]->count);
        self::assertSame('', $rows[0]->share);
        self::assertNull($rows[0]->labelHref);
        self::assertNull($rows[0]->action);
        self::assertNull($rows[0]->shareBar);
    }

    #[DataProvider('rejectedAnalysisKeys')]
    public function testFromTableWidgetRejectsEachAnalysisKey(string $key, mixed $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains($key);

        RankingTableRows::fromTableWidget([
            'rows' => [],
            $key => $value,
        ], static fn (): string => '/unused');
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function rejectedAnalysisKeys(): iterable
    {
        yield 'summary' => ['summaryStats', ['meanDisplay' => '1']];
        yield 'footer' => ['footerRow', ['count' => '1']];
    }

    public function testFromTableWidgetRejectsNonListRows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('rows must be a list');

        RankingTableRows::fromTableWidget([
            'rows' => 'not-a-list',
        ], static fn (): string => '/unused');
    }

    public function testFromTableWidgetRejectsANonListRow(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('list of cells');

        RankingTableRows::fromTableWidget([
            'rows' => ['not-a-row'],
        ], static fn (): string => '/unused');
    }

    public function testFromComparisonSideFormatsSideAWithoutDeltas(): void
    {
        $target = new StatisticWidgetNavigationTarget('stats.insights.open', 'app_explore_indication_show');
        $rows = RankingTableRows::fromComparisonSide([
            $this->comparisonRow(rankA: null, countA: null, shareA: null, labelTarget: $target),
            $this->comparisonRow(rankA: 2, countA: 8, shareA: 12.5),
        ], false, 'stats-top-lists-comparison-table-a', self::countIn('de'), self::shareIn('de'), static fn (StatisticWidgetNavigationTarget $navigationTarget): string => '/'.$navigationTarget->route);

        self::assertSame('—', $rows[0]->rank);
        self::assertSame('—', $rows[0]->count);
        self::assertSame('—', $rows[0]->share);
        self::assertSame('/app_explore_indication_show', $rows[0]->labelHref);
        self::assertNull($rows[0]->rankShift);
        self::assertNull($rows[0]->countDelta);
        self::assertNull($rows[0]->shareDelta);
        self::assertSame('stats-top-lists-comparison-table-a-row-acs', $rows[0]->testId);
        self::assertSame('2', $rows[1]->rank);
        self::assertSame('8', $rows[1]->count);
        self::assertSame("12,5\u{00A0}%", $rows[1]->share);
    }

    public function testFromComparisonSideShowsASmallShareWithItsRoundingLimit(): void
    {
        // #2998: 1 of 5,000 reaches the table unrounded and reads "< 0.1%", not "0.0%".
        $rows = RankingTableRows::fromComparisonSide([
            $this->comparisonRow(shareA: 0.02),
        ], false, 'stats-top-lists-comparison-table-a', self::countIn('en'), self::shareIn('en'), static fn (): string => '/label');

        self::assertSame("<\u{00A0}0.1%", $rows[0]->share);
    }

    public function testComparisonRowsShowTheCountWithTheThousandsSeparatorOfTheReader(): void
    {
        $row = $this->comparisonRow(countA: 445, countB: 3612);

        self::assertSame('445', $this->rows('de')->comparisonRows([$row], false, 'side-a')[0]->count);
        self::assertSame('3.612', $this->rows('de')->comparisonRows([$row], true, 'side-b')[0]->count);
        self::assertSame('3,612', $this->rows('en')->comparisonRows([$row], true, 'side-b')[0]->count);
    }

    public function testFromComparisonSidePutsDeltaAndNewRankOnlyOnSideB(): void
    {
        $rows = RankingTableRows::fromComparisonSide([
            $this->comparisonRow(rankB: 1, countB: 9, shareB: 4.0, deltaCount: 3, deltaShare: -1.5, rankMovement: 2),
            $this->comparisonRow(identity: 'new', rankB: 4, countB: 1, shareB: 0.4, deltaCount: 1, deltaShare: 0.4, rankMovement: 4, onlyInB: true),
        ], true, 'stats-top-lists-comparison-table-b', self::countIn('en'), self::shareIn('en'), static fn (): string => '/label');

        self::assertNotNull($rows[0]->rankShift);
        self::assertFalse($rows[0]->rankShift->entered);
        self::assertSame(2, $rows[0]->rankShift->rankDelta);
        self::assertSame(3, $rows[0]->countDelta);
        self::assertSame(-1.5, $rows[0]->shareDelta);
        self::assertSame('4.0%', $rows[0]->share);
        self::assertNotNull($rows[1]->rankShift);
        self::assertTrue($rows[1]->rankShift->entered);
        self::assertNull($rows[1]->countDelta);
        self::assertNull($rows[1]->shareDelta);
    }

    public function testWidgetAndComparisonRowsResolveNavigationUrlsFromTheRequest(): void
    {
        $target = new StatisticWidgetNavigationTarget('stats.insights.open', 'app_explore_indication_show', ['publicId' => 'acs'], mergeRequestQuery: false);
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturn('/explore/indications/acs');
        $requestStack = new RequestStack([Request::create('/statistics/top-lists/top_diagnoses')]);
        $rows = new RankingTableRows(new StatisticsNavigationUrlBuilder($router), $requestStack, new CellSuppressionLabel(new IdentityTranslator()), new ShareFormatter(new IdentityTranslator()));

        $widgetRows = $rows->widgetRows([
            'rows' => [['1', 'ACS', '4', '10.0%']],
            'labelRowTargets' => [$target],
            'insightRowTargets' => [$target],
            'shareBars' => [10.0],
        ]);
        $comparisonRows = $rows->comparisonRows([
            $this->comparisonRow(labelTarget: $target),
        ], false, 'side-a');

        self::assertSame('/explore/indications/acs', $widgetRows[0]->labelHref);
        self::assertSame('/explore/indications/acs', $widgetRows[0]->action?->href);
        self::assertSame('/explore/indications/acs', $comparisonRows[0]->labelHref);
    }

    public function testNavigationUrlFallsBackWhenThereIsNoRequest(): void
    {
        $target = new StatisticWidgetNavigationTarget('stats.insights.open', 'app_explore_indication_show');
        $rows = new RankingTableRows(
            new StatisticsNavigationUrlBuilder($this->createStub(UrlGeneratorInterface::class)),
            new RequestStack(),
            new CellSuppressionLabel(new IdentityTranslator()),
            new ShareFormatter(new IdentityTranslator()),
        );

        $widgetRows = $rows->widgetRows([
            'rows' => [['1', 'ACS', '4', '10.0%']],
            'labelRowTargets' => [$target],
        ]);

        self::assertSame('#', $widgetRows[0]->labelHref);
    }

    public function testRankShiftCellClassFollowsEnteredAndDirection(): void
    {
        self::assertSame('stats-rank-shift-new', new RankingTableRankShift(entered: true, rankDelta: 2)->cellClass());
        self::assertSame('stats-rank-shift-up', new RankingTableRankShift(rankDelta: 1)->cellClass());
        self::assertSame('stats-rank-shift-down', new RankingTableRankShift(rankDelta: -4)->cellClass());
        self::assertSame('', new RankingTableRankShift(rankDelta: 0)->cellClass());
        self::assertSame('', new RankingTableRankShift()->cellClass());
    }

    public function testHiddenComparisonCellsShowTheirTextInsteadOfTheCount(): void
    {
        $row = new TopListComparisonRow(
            identity: 'acs',
            label: 'ACS',
            rankA: 2,
            countA: null,
            shareA: null,
            rankB: 1,
            countB: 40,
            shareB: 20.0,
            deltaCount: null,
            deltaShare: null,
            rankMovement: 1,
            onlyInA: false,
            onlyInB: false,
            suppressionA: CellSuppressionReason::Cases,
        );

        $sideA = $this->rows()->comparisonRows([$row], false, 'side-a')[0];
        $sideB = $this->rows()->comparisonRows([$row], true, 'side-b')[0];

        self::assertSame(['stats.cell_suppression.cases', 'stats.cell_suppression.cases'], [$sideA->count, $sideA->share]);
        self::assertSame(['40', null, null], [$sideB->count, $sideB->countDelta, $sideB->shareDelta]);
    }

    public function testFromInsightValuesFormatsTheCountInTheReadersLocale(): void
    {
        $row = new InsightValueRow(id: 4, label: 'STEMI', count: 1200, url: '/statistics/insights/indications/4', shareDisplay: '12.5%', rank: 2);

        self::assertSame('1.200', $this->rows('de')->fromInsightValues([$row], 'explore')[0]->count);
        self::assertSame('1,200', $this->rows('en')->fromInsightValues([$row], 'explore')[0]->count);
    }

    /** @return \Closure(int): string */
    private static function countIn(string $locale): \Closure
    {
        return static fn (int $count): string => LocaleNumberFormat::count($count, $locale);
    }

    /** @return \Closure(float): string */
    private static function shareIn(string $locale): \Closure
    {
        return static fn (float $share): string => new ShareFormatter(new IdentityTranslator())->format($share, $locale, short: true);
    }

    private function rows(?string $locale = null): RankingTableRows
    {
        $requestStack = new RequestStack();
        if (null !== $locale) {
            $request = Request::create('/statistics/insights');
            $request->setLocale($locale);
            $requestStack->push($request);
        }

        return new RankingTableRows(
            new StatisticsNavigationUrlBuilder($this->createStub(UrlGeneratorInterface::class)),
            $requestStack,
            new CellSuppressionLabel(new IdentityTranslator()),
            new ShareFormatter(new IdentityTranslator()),
        );
    }

    private function comparisonRow(
        string $identity = 'acs',
        ?int $rankA = 1,
        ?int $countA = 10,
        ?float $shareA = 10.0,
        ?int $rankB = 1,
        ?int $countB = 10,
        ?float $shareB = 10.0,
        ?int $deltaCount = 0,
        ?float $deltaShare = 0.0,
        ?int $rankMovement = 0,
        bool $onlyInB = false,
        ?StatisticWidgetNavigationTarget $labelTarget = null,
    ): TopListComparisonRow {
        return new TopListComparisonRow(
            identity: $identity,
            label: 'ACS',
            rankA: $rankA,
            countA: $countA,
            shareA: $shareA,
            rankB: $rankB,
            countB: $countB,
            shareB: $shareB,
            deltaCount: $deltaCount,
            deltaShare: $deltaShare,
            rankMovement: $rankMovement,
            onlyInA: false,
            onlyInB: $onlyInB,
            labelTarget: $labelTarget,
        );
    }
}
