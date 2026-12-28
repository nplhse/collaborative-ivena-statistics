<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\SummarizedReport\Monthly\Dto\MonthlyReportClosedDepartmentView;
use App\Statistics\Application\SummarizedReport\Monthly\Dto\MonthlyReportView;
use App\Statistics\Application\SummarizedReport\TransportTimeProfile\Dto\TransportTimeProfileView;
use App\Statistics\ClosedDepartmentAssignments\Application\DTO\ClosedDepartmentTransportStats;
use App\Statistics\HospitalPopulation\Application\DTO\AllocationBasisSummary;
use App\Statistics\HospitalPopulation\Application\DTO\AllocationCrossTable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

/**
 * #3090: a chart with nothing but hidden values and zeros is replaced by a blank chart that says so and offers a way
 * on; a chart with zeros only is drawn.
 */
final class HiddenChartTemplateTest extends KernelTestCase
{
    /** One hidden value next to a zero, and two zeros. */
    private const array HIDDEN = [[null, 0], ['< 10', null]];
    private const array ZEROS = [[0, 0], [null, null]];

    private const string HIDDEN_BARS_NOTE = '[data-testid="stats-hidden-values-legend"]';

    #[\Override]
    protected function setUp(): void
    {
        self::getContainer()->get(LocaleSwitcher::class)->setLocale('en');
    }

    #[\Override]
    protected function tearDown(): void
    {
        self::getContainer()->get(LocaleSwitcher::class)->reset();

        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function charts(): iterable
    {
        yield 'monthly report' => ['stats-monthly-report-chart', 'monthly'];
        yield 'transport time profile' => ['stats-ttp-chart-card', 'profile'];
        yield 'closed departments, time series' => ['stats-closed-department-time-series', 'closedTimeSeries'];
        yield 'closed departments, transport times' => ['stats-closed-department-transport', 'closedTransport'];
        yield 'hospital population, tier' => ['stats-hospital-population-chart-tier', 'population'];
        yield 'hospital population, size' => ['stats-hospital-population-chart-size', 'population'];
        yield 'hospital population, location' => ['stats-hospital-population-chart-location', 'population'];
    }

    #[DataProvider('charts')]
    public function testOnlyHiddenValuesReplaceTheChart(string $testId, string $page): void
    {
        $card = $this->card($testId, $page, self::HIDDEN);

        self::assertCount(1, $card->filter('[data-testid="chart-card-all-hidden"]'));
        self::assertCount(1, $card->filter('[data-testid="chart-card-all-hidden"] .btn'));
        self::assertCount(0, $card->filter($this->chart()));
        self::assertCount(0, $card->filter('.card-header button'));
    }

    #[DataProvider('charts')]
    public function testZerosAreDrawn(string $testId, string $page): void
    {
        $card = $this->card($testId, $page, self::ZEROS);

        self::assertCount(0, $card->filter('[data-testid="chart-card-all-hidden"]'));
        self::assertCount(1, $card->filter($this->chart()));
    }

    /** #3441 */
    #[TestWith(['stats-monthly-report-chart', 'monthly'])]
    #[TestWith(['stats-closed-department-transport', 'closedTransport'])]
    #[TestWith(['stats-hospital-population-chart-tier', 'population'])]
    public function testABarChartExplainsTheMarkOfAHiddenBar(string $testId, string $page): void
    {
        $oneHidden = $this->card($testId, $page, [[12, null], [null, '< 10']]);
        $zeros = $this->card($testId, $page, self::ZEROS);

        self::assertSame('Grey line: value hidden', trim($oneHidden->filter(self::HIDDEN_BARS_NOTE)->text()));
        self::assertCount(0, $zeros->filter(self::HIDDEN_BARS_NOTE));
    }

    public function testAHiddenHeatmapDoesNotSayThatThereAreNoCases(): void
    {
        $hidden = $this->card('stats-closed-department-heatmap', 'closedTimeSeries', self::HIDDEN);
        $empty = $this->card('stats-closed-department-heatmap', 'closedTimeSeries', self::ZEROS);

        self::assertCount(1, $hidden->filter('[data-testid="chart-card-all-hidden"]'));
        self::assertCount(0, $empty->filter('[data-testid="chart-card-all-hidden"]'));
        self::assertStringContainsString('No data', $empty->text());
    }

    public function testActiveFiltersCanBeResetFromTheHiddenChart(): void
    {
        $html = self::getContainer()->get(Environment::class)->render('@Statistics/_hidden_chart_actions.html.twig', [
            'statsFilterDrawer' => ['activeCount' => 1],
            'statsFilterDrawerResetUrl' => '/statistics/?period=all',
        ]);

        self::assertSame('/statistics/?period=all', new Crawler($html)->filter('a')->attr('href'));
    }

    private function chart(): string
    {
        return '.card-body [class^="chart-"]:not([data-placeholder-chart])';
    }

    /** @param array{list<int|null>, list<string|null>} $chart values and texts of the hidden ones */
    private function card(string $testId, string $page, array $chart): Crawler
    {
        [$values, $labels] = $chart;
        [$template, $context] = match ($page) {
            'monthly' => ['reports/types/monthly.html.twig', ['report' => $this->monthlyReport($values, $labels)]],
            'profile' => ['reports/types/transport_time_profile.html.twig', ['report' => $this->profile($values, $labels)]],
            'closedTimeSeries' => ['closed_department_assignments/_time_series.html.twig', [
                'dashboard' => ['heatmap' => ['maxCount' => 0]],
                'chartPayload' => [
                    'timeSeries' => ['counts' => $values, 'suppressedLabels' => $labels],
                    'heatmap' => ['matrix' => [$values], 'suppressedLabels' => [$labels]],
                ],
            ]],
            'closedTransport' => ['closed_department_assignments/_transport.html.twig', [
                'dashboard' => ['transport' => ClosedDepartmentTransportStats::empty()],
                'chartPayload' => ['transport' => [
                    'closedShares' => $values,
                    'totalShares' => $values,
                    'closedSuppressedLabels' => $labels,
                    'totalSuppressedLabels' => $labels,
                ]],
                'statisticsFilter' => new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::AllTime),
            ]],
            'population' => ['hospital_population/_allocation_basis.html.twig', [
                'result' => ['allocationBasis' => new AllocationBasisSummary([], [], [], new AllocationCrossTable([], []), new AllocationCrossTable([], []))],
                'chartPayload' => array_fill_keys(
                    ['allocationByTier', 'allocationBySize', 'allocationByLocation'],
                    ['series' => [['name' => 'Allocations', 'data' => $values]], 'suppressedLabels' => $labels],
                ),
            ]],
            default => throw new \LogicException($page),
        };
        $html = self::getContainer()->get(Environment::class)->render('@Statistics/'.$template, $context);

        return new Crawler($html)->filter(\sprintf('[data-testid="%s"]', $testId));
    }

    /**
     * @param list<int|null>    $values
     * @param list<string|null> $labels
     */
    private function monthlyReport(array $values, array $labels): MonthlyReportView
    {
        return new MonthlyReportView(
            periodLabel: 'March 2024',
            year: 2024,
            month: 3,
            hasData: true,
            allocationCount: 0,
            withPhysicianPercent: null,
            withPhysicianMomPercent: null,
            meanTransportMinutes: null,
            meanTransportMomMinutes: null,
            resusPercent: null,
            resusMomPercent: null,
            urgencySegments: [],
            genderSegments: [],
            topDiagnoses: [],
            topOccasions: [],
            topDepartments: [],
            closedDepartment: new MonthlyReportClosedDepartmentView(0, null, null, 0, 0, [], '/'),
            insights: [],
            dailyChart: [
                'chartType' => 'bar',
                'labels' => ['1', '2'],
                'counts' => $values,
                'suppressedLabels' => $labels,
                'valueLabel' => '',
                'xAxisLabel' => '',
                'yAxisLabel' => '',
            ],
            importCreateUrl: '/',
            dashboardUrl: '/',
            benchmarkingUrl: '/',
            previousMonthLabel: 'February 2024',
            previousYear: 2024,
            previousMonth: 2,
            nextMonthLabel: null,
            nextYear: null,
            nextMonth: null,
            nextEnabled: false,
        );
    }

    /**
     * @param list<int|null>    $values
     * @param list<string|null> $labels
     */
    private function profile(array $values, array $labels): TransportTimeProfileView
    {
        return new TransportTimeProfileView(
            hasData: true,
            allocationCount: 0,
            knownTransportCount: 0,
            unknownTransportCount: 0,
            contextLine: '',
            scopeLabel: '',
            periodLabel: '',
            importCreateUrl: '/',
            dashboardUrl: '/',
            explorerTransportTimeUrl: '/',
            bucketLabels: [],
            chartSpecs: ['cases' => ['counts' => $values, 'suppressedLabels' => $labels]],
            insights: [],
            matrixSections: [],
            rankedSections: [],
            drawerFilterActive: false,
        );
    }
}
