<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\Benchmarking\Application\DTO\BenchmarkMetricKey;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * Every comparison page renders its own cards with placeholders when the comparison is withheld (#1876): titles stay,
 * no chart controller, payload, lazy frame or value reaches the markup. All data below carries the same sentinel
 * count, so a single leaked figure shows up.
 */
final class ComparisonWithheldPagesTest extends KernelTestCase
{
    private const int SENTINEL = 4711;

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function pages(): iterable
    {
        yield 'insights dashboard' => ['@Statistics/indication_dashboard/_content.html.twig', 'insights', [
            'stats-indication-time-series', 'stats-indication-heatmap', 'stats-indication-age-groups', 'stats-indication-transport-time',
        ]];
        yield 'insights compare' => ['@Statistics/insights/_compare_content.html.twig', 'compare', [
            'stats-insights-compare-case-distribution', 'stats-insights-compare-age-groups', 'stats-insights-compare-transport-time',
        ]];
        yield 'benchmarking' => ['@Statistics/benchmarking/_content.html.twig', 'benchmark', [
            'stats-benchmark-case-distribution', 'stats-benchmark-demographics-age', 'stats-benchmark-transport-times',
        ]];
        yield 'monthly report' => ['@Statistics/reports/types/monthly.html.twig', 'monthly', ['stats-monthly-report-chart']];
        yield 'transport time profile' => ['@Statistics/reports/types/transport_time_profile.html.twig', 'ttp', ['stats-ttp-chart-card']];
    }

    /** @param list<string> $chartCards */
    #[DataProvider('pages')]
    public function testWithheldPageKeepsItsChartCardsAndRendersNoData(string $template, string $page, array $chartCards): void
    {
        $crawler = $this->render($template, $this->context($page));

        self::assertSame(
            [array_fill(0, \count($chartCards), 1), 0, 0, true],
            [
                array_map(static fn (string $id): int => $crawler->filter(\sprintf('[data-testid="%s"] [data-testid="chart-card-withheld"]', $id))->count(), $chartCards),
                $crawler->filter('[data-controller], turbo-frame, [data-indication-dashboard-charts-target], [data-benchmarking-charts-target]')->count(),
                substr_count(str_replace([',', '.'], '', $crawler->html()), (string) self::SENTINEL),
                $crawler->filter('.withheld-placeholder')->count() > \count($chartCards),
            ],
        );
    }

    /** @return array<string, mixed> */
    private function context(string $page): array
    {
        $s = self::SENTINEL;
        $rows = [['labelTranslationKey' => 'Ground', 'count' => $s, 'percent' => 100.0]];
        $segments = [['labelTranslationKey' => 'Female', 'label' => 'Female', 'barClass' => 'bg-primary', 'count' => $s, 'percent' => 100]];
        $distribution = ['buckets' => [['key' => 'a', 'label' => 'A', 'primaryShare' => $s, 'comparisonShare' => $s]]];
        $metric = [
            'key' => BenchmarkMetricKey::Total, 'format' => ['value' => 'count'], 'absoluteDelta' => $s,
            'primaryValue' => $s, 'comparisonValue' => $s, 'ratio' => $s, 'hasRatio' => true,
        ];
        $base = ['comparisonWithheld' => true, 'comparePeriods' => ['a' => 'year', 'b' => 'year'], 'chartPayload' => ['values' => [$s]]];

        return $base + match ($page) {
            'insights' => ['dashboard' => [
                'summaryDeck' => ['caseCount' => $s, 'genderSegments' => $segments, 'urgencySegments' => $segments],
                'metrics' => ['totalIndication' => $s, 'totalBaseline' => $s, 'meanTransportMinutesIndication' => $s],
                'medianAge' => $s,
                'ageGroupDistribution' => $rows,
                'transportTimeDistribution' => $rows,
                'resourcesDistribution' => $rows,
                'clinicalFeatures' => $rows,
                'transportDistribution' => $rows,
                'transportTypeCases' => $s,
                'insights' => [['id' => 'x', 'ratio' => $s]],
            ]],
            'compare' => [
                'insightDashboardUrlA' => '/a',
                'insightDashboardUrlB' => '/b',
                'report' => [
                    'header' => [
                        'labelA' => 'Stroke', 'labelB' => 'Sepsis', 'dimensionLabelA' => 'Indication', 'dimensionLabelB' => 'Indication',
                        'filterLabelA' => 'All', 'filterLabelB' => 'All', 'totalA' => $s, 'totalB' => $s,
                    ],
                    'hasInsufficientData' => true,
                    'kpiMetrics' => [$metric],
                    'suppressRatios' => false,
                    'insights' => [['ratio' => $s]],
                    'genderDistribution' => $distribution,
                    'urgencyDistribution' => $distribution,
                    'resourcesDistribution' => $distribution,
                    'clinicalFeaturesDistribution' => $distribution,
                    'transportTypeDistribution' => $distribution,
                ],
            ],
            'benchmark' => ['report' => [
                'header' => [
                    'primaryScopeLabel' => 'Mine', 'primaryPeriodLabel' => '2026', 'primaryTotal' => $s,
                    'comparisonScopeLabel' => 'State', 'comparisonPeriodLabel' => '2026', 'comparisonTotal' => $s,
                ],
                'hasInsufficientData' => true,
                'kpiMetrics' => [$metric],
                'suppressRatios' => false,
                'insights' => [['ratio' => $s]],
                'gender' => $distribution,
                'urgency' => $distribution,
                'resourceProfile' => $distribution,
                'clinicalFeatures' => $distribution,
                'transportType' => $distribution,
            ]],
            'monthly' => ['report' => [
                'hasData' => false,
                'allocationCount' => $s,
                'allocationTrend' => [$s, $s],
                'genderSegments' => $segments,
                'urgencySegments' => $segments,
                'insights' => [['title' => (string) $s, 'body' => (string) $s, 'note' => null]],
                'dailyChart' => ['values' => [$s]],
                'withPhysicianPercent' => $s, 'withPhysicianMomPercent' => $s,
                'meanTransportMinutes' => $s, 'meanTransportMomMinutes' => $s,
                'resusPercent' => $s, 'resusMomPercent' => $s,
                'closedDepartment' => [
                    'detailUrl' => '/closures', 'closedCount' => $s, 'sharePercent' => $s, 'closedMomPercent' => $s,
                    'departmentCount' => $s, 'totalDepartmentCount' => $s, 'urgencySegments' => $segments,
                ],
                'topDiagnoses' => [['rank' => 1, 'label' => 'Stroke', 'count' => $s, 'shareDisplay' => '100 %']],
                'topOccasions' => [],
                'topDepartments' => [],
                'benchmarkingUrl' => '/benchmarking',
            ]],
            'ttp' => ['report' => [
                'hasData' => false,
                'unknownTransportCount' => $s,
                'geographicMapPayload' => ['values' => [$s]],
                'chartSpecs' => ['cases' => ['values' => [$s]]],
                'insights' => [['title' => (string) $s, 'body' => (string) $s]],
                'matrixSections' => [['values' => [$s]]],
                'rankedSections' => [['values' => [$s]]],
            ]],
            default => [],
        };
    }

    /** @param array<string, mixed> $context */
    private function render(string $template, array $context): Crawler
    {
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return new Crawler($twig->render($template, $context));
    }
}
