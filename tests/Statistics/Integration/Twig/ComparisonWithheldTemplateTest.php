<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticWidget;
use App\Statistics\Application\DTO\StatisticWidgetType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

final class ComparisonWithheldTemplateTest extends KernelTestCase
{
    /** A count that appears in every data source below; it must never reach a withheld page. */
    private const int SENTINEL = 4711;

    public function testNoticeOffersBothActions(): void
    {
        $crawler = $this->render('@Statistics/_comparison_withheld_notice.html.twig', [
            'statsShowFilterDrawer' => true,
            'comparisonWidenUrl' => '/statistics/reports/monthly?scope=public',
        ]);

        self::assertSame(
            ['Not enough hospitals for this selection', '/statistics/reports/monthly?scope=public', '#statistics-filters-drawer'],
            [
                trim($crawler->filter('.alert-heading')->text()),
                $crawler->filter('[data-testid="stats-comparison-withheld-widen"]')->attr('href'),
                $crawler->filter('[data-testid="stats-comparison-withheld-filters-open"]')->attr('data-bs-target'),
            ],
        );
    }

    public function testNoticeWithoutWiderSelectionOrFilterDrawerShowsOnlyTheText(): void
    {
        $crawler = $this->render('@Statistics/_comparison_withheld_notice.html.twig', []);

        self::assertSame(
            [1, 0, 0],
            [
                $crawler->filter('[data-testid="stats-comparison-withheld"]')->count(),
                $crawler->filter('[data-testid="stats-comparison-withheld-widen"]')->count(),
                $crawler->filter('[data-testid="stats-comparison-withheld-filters-open"]')->count(),
            ],
        );
    }

    public function testWithheldDashboardKeepsItsCardsAndRendersNoChartData(): void
    {
        $crawler = $this->render('@Statistics/dashboard/_overview_content.html.twig', $this->withheldDashboardContext());

        self::assertSame(
            [1, 6, 0, 0, 0],
            [
                $crawler->filter('[data-testid="stats-comparison-withheld"]')->count(),
                $crawler->filter('[data-testid="stats-charts"] .card-title')->count(),
                $crawler->filter('[data-controller], turbo-frame, [data-indication-dashboard-charts-target]')->count(),
                substr_count(str_replace([',', '.'], '', $crawler->html()), (string) self::SENTINEL),
                preg_match('/\d/', $crawler->filter('[data-testid="stats-charts"] .card-body')->text('')),
            ],
        );
    }

    public function testWithheldSummaryDeckKeepsItsTitlesAndShowsNoValues(): void
    {
        $crawler = $this->render('@Statistics/dashboard/_hospital_summary_deck.html.twig', [
            'comparisonWithheld' => true,
            'widget' => $this->summaryWidget(),
        ]);

        self::assertSame(
            ['Gender', 'Urgency', 1, 2, 0],
            [
                trim($crawler->filter('.card-body p')->eq(0)->text()),
                trim($crawler->filter('.card-body p')->eq(1)->text()),
                $crawler->filter('[data-testid="kpi-withheld"]')->count(),
                $crawler->filter('[data-testid="distribution-withheld"]')->count(),
                substr_count(str_replace([',', '.'], '', $crawler->html()), (string) self::SENTINEL),
            ],
        );
    }

    /** @return array<string, mixed> */
    private function withheldDashboardContext(): array
    {
        $rows = [['labelTranslationKey' => 'Ground', 'count' => self::SENTINEL, 'percent' => 100.0]];

        return [
            'comparisonWithheld' => true,
            'hospitalSummaryWidgets' => [],
            'clinicalFeatureWidgets' => [],
            'overviewPortalLinks' => [],
            'overviewSelfBenchmarkUrl' => '/statistics/self-benchmark',
            'overviewTopReportsUrl' => '/statistics/top-reports',
            'statisticsFilter' => new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Last12Months),
            'overviewWidgetFrames' => [],
            'executiveDashboard' => [
                'charts' => [
                    'chartPayload' => ['timeSeries' => ['values' => [self::SENTINEL]]],
                    'transportDistribution' => $rows,
                    'transportTypeCases' => self::SENTINEL,
                    'transportTimeDistribution' => $rows,
                    'transportTimeValues' => self::SENTINEL,
                ],
                'indication' => [
                    'insightsUrl' => '/statistics/insights',
                    'rows' => [['rank' => 1, 'url' => null, 'label' => 'Stroke', 'count' => self::SENTINEL, 'shareDisplay' => '100 %']],
                ],
            ],
        ];
    }

    private function summaryWidget(): StatisticWidget
    {
        $segment = ['labelTranslationKey' => 'Female', 'barClass' => 'bg-primary', 'count' => self::SENTINEL, 'percent' => 100];

        return new StatisticWidget(StatisticWidgetType::SummaryDeck, 'summary', [
            'kpi' => ['subheaderTranslationKey' => 'Allocations', 'value' => self::SENTINEL],
            'gender' => ['titleTranslationKey' => 'Gender', 'segments' => [$segment], 'actions' => []],
            'urgency' => ['titleTranslationKey' => 'Urgency', 'segments' => [$segment], 'actions' => []],
        ]);
    }

    /** @param array<string, mixed> $context */
    private function render(string $template, array $context): Crawler
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return new Crawler($twig->render($template, $context));
    }
}
