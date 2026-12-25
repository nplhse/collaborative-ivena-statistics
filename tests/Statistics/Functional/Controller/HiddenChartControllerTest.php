<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Tests\Statistics\Support\SeedsCellSuppressionCases;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

/**
 * #2996: a chart that shows nothing but hidden values says so. The CellFew indication has 3 cases, so every chart of
 * its dashboard is hidden. All 22 cases share one month and one transport-time bar, which are shown; no cell of the
 * weekday heatmaps has ten cases.
 */
#[Group('materialized-view')]
#[ShareSetUpBeforeClassChanges]
final class HiddenChartControllerTest extends DashboardControllerTestCase
{
    use ClockSensitiveTrait;
    use CreatesDataForTheClass;
    use SeedsCellSuppressionCases;

    private const string EXPLORER_URL = '/statistics/analysis/explorer?scope=public&period=all&guide=matrix&row=weekday&column=hour&metric=allocation_count';

    /** @var array{indicationId: int, fewIndicationId: int} */
    private static array $ids = ['indicationId' => 0, 'fewIndicationId' => 0];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        self::$ids = self::createDataForTheClass(static fn (): array => self::seedCellSuppressionCases());
    }

    /** @return iterable<string, array{string, array<string, bool>}> */
    public static function pages(): iterable
    {
        yield 'insights' => ['/statistics/insights/indications/{few}?scope=public&period=all', [
            'stats-indication-time-series' => true,
            'stats-indication-heatmap' => true,
            'stats-indication-age-groups' => true,
            'stats-indication-transport-time' => true,
        ]];
        yield 'overview' => ['/statistics/?scope=public&period=all', [
            'stats-overview-heatmap' => true,
            'stats-overview-transport-time' => false,
        ]];
        yield 'benchmarking' => ['/statistics/benchmarking?scope=public&period=all&comparison_scope=public&comparison_period=all', [
            'stats-benchmark-case-distribution' => true,
            'stats-benchmark-transport-times' => false,
        ]];
        yield 'insights compare, one side shown' => ['/statistics/insights/compare?scope=public&period=all&subject_a_dimension=indications&subject_a_id={big}&subject_b_dimension=indications&subject_b_id={few}', [
            'stats-insights-compare-case-distribution' => true,
            'stats-insights-compare-transport-time' => false,
        ]];
    }

    /** @param array<string, bool> $cards card => whether all its values are hidden */
    #[DataProvider('pages')]
    public function testParticipantSeesWhichChartsAreHidden(string $url, array $cards): void
    {
        $crawler = $this->page($url, false);

        self::assertSame($cards, $this->hiddenCards($crawler, array_keys($cards)));
        self::assertCount(1, $crawler->filter('[data-testid="stats-cell-suppression-note"]'));
    }

    /** @param array<string, bool> $cards */
    #[DataProvider('pages')]
    public function testAdministratorSeesEveryChart(string $url, array $cards): void
    {
        self::assertSame(array_fill_keys(array_keys($cards), false), $this->hiddenCards($this->page($url, true), array_keys($cards)));
    }

    public function testHiddenHeatmapOffersNoSecondView(): void
    {
        $crawler = $this->page('/statistics/insights/indications/{few}?scope=public&period=all', false);

        self::assertCount(0, $crawler->filter('[data-testid="stats-indication-heatmap"] button[data-indication-dashboard-charts-mode-param]'));
    }

    public function testTheExplorerSaysThatAllValuesAreHiddenAndKeepsTheTable(): void
    {
        $crawler = $this->page(self::EXPLORER_URL, false);
        self::assertCount(1, $crawler->filter('[data-testid="stats-analysis-explorer-chart-card"] [data-testid="chart-card-all-hidden"]'));
        self::assertCount(0, $crawler->filter('[data-testid="stats-analysis-explorer-chart"], [data-testid="stats-analysis-explorer-export-png"], [data-generic-analysis-chart-specs-value]'));
        self::assertNotCount(0, $crawler->filter('[data-testid="stats-analysis-explorer-chart-type-heatmap"]'));
        self::assertStringContainsString('< 10', $crawler->filter('table')->text());
    }

    public function testAdministratorSeesTheExplorerChart(): void
    {
        $crawler = $this->page(self::EXPLORER_URL, true);

        self::assertCount(0, $crawler->filter('[data-testid="chart-card-all-hidden"]'));
        self::assertCount(1, $crawler->filter('[data-testid="stats-analysis-explorer-chart"]'));
        self::assertCount(1, $crawler->filter('[data-testid="stats-analysis-explorer-export-png"]'));
    }

    /**
     * A hidden card has the text and neither a chart element nor a download.
     *
     * @param list<string> $cards
     *
     * @return array<string, bool>
     */
    private function hiddenCards(Crawler $crawler, array $cards): array
    {
        $hidden = [];
        foreach ($cards as $id) {
            $card = $crawler->filter(sprintf('[data-testid="%s"]', $id));
            $text = $card->filter('[data-testid="chart-card-all-hidden"]')->count();
            self::assertSame(
                [1 - $text, 1 - $text],
                [$card->filter('[data-testid="chart-card-download"]')->count(), $card->filter('.card-body [class^="chart-"]:not([data-placeholder-chart])')->count()],
                $id,
            );
            $hidden[$id] = 1 === $text;
        }

        return $hidden;
    }

    private function page(string $url, bool $administrator): Crawler
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $administrator ? $this->createClientAsAdministrator() : $this->createClientAsRoleUser();
        $crawler = $client->request(Request::METHOD_GET, strtr($url, [
            '{big}' => (string) self::$ids['indicationId'],
            '{few}' => (string) self::$ids['fewIndicationId'],
        ]));
        $this->assertResponseIsSuccessful();

        return $crawler;
    }
}
