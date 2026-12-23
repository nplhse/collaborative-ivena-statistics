<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer\Application\PublicAnalysis;

use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisProvider;
use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisStatus;
use App\Statistics\AnalysisExplorer\Infrastructure\Query\ExplorerCasesPerHospitalQuery;
use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisViewVisibility;
use App\Statistics\Infrastructure\Repository\SavedExplorerViewRepository;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Cases per hospital and urgency in March 2024, 10 of each hospital:
 *
 * | Hospital | 1  | 2  | 3 |
 * |----------|----|----|---|
 * | 1        | 5  | 4  | 1 |
 * | 2        | 5  | 4  | 1 |
 * | 3        | 5  | 4  | 1 |
 * | total    | 15 | 12 | 3 |
 *
 * Urgency 3 has fewer than 10 cases. Urgency 2 is hidden with it, because 30 - 15 - 12 = 3.
 */
#[ResetDatabase]
final class PublicAnalysisProviderTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use InsertsProjectionRowsTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-05-14 10:00:00');
    }

    public function testShowsTheViewAsAGuestSeesIt(): void
    {
        $this->insertMarch();

        $analysis = $this->provider()->get($this->saveView(), 'en');

        self::assertSame(PublicAnalysisStatus::Shown, $analysis->status);
        self::assertSame('bar', $analysis->defaultChartType);
        self::assertEquals([15, null, null], $analysis->chartSpecs['bar']['values']);
        self::assertSame([null, 'hidden', '< 10'], $analysis->chartSpecs['bar']['suppressedLabels']);
        self::assertStringContainsString('March 2024', $analysis->summary);
        self::assertFalse($analysis->coversWholePeriod);
        self::assertSame('2026-05-14', $analysis->computedAt?->format('Y-m-d'));
    }

    public function testKeepsTheResultUntilTheRefresh(): void
    {
        $this->insertMarch();
        $viewId = $this->saveView();
        $this->provider()->get($viewId, 'en');

        // Urgency 3 grows from 3 to 18 cases, so no value has to be hidden any more.
        $this->insertCases([3 => 5]);
        // The refresh runs in a worker, which resets its services between two messages.
        self::getContainer()->get(ExplorerCasesPerHospitalQuery::class)->reset();

        self::assertEquals([15, null, null], $this->provider()->get($viewId, 'en')->chartSpecs['bar']['values']);
        self::assertEquals([15, 12, 18], $this->provider()->refresh($viewId, 'en')->chartSpecs['bar']['values']);
        self::assertEquals([15, 12, 18], $this->provider()->get($viewId, 'en')->chartSpecs['bar']['values']);
    }

    public function testAFailedRefreshKeepsTheResult(): void
    {
        $this->insertMarch();
        $viewId = $this->saveView();
        $this->provider()->get($viewId, 'en');

        self::getContainer()->get(Connection::class)->executeStatement('ALTER TABLE allocation_stats_projection RENAME TO projection_gone');

        self::assertSame(PublicAnalysisStatus::Failed, $this->provider()->refresh($viewId, 'en')->status);
        self::assertSame(PublicAnalysisStatus::Shown, $this->provider()->get($viewId, 'en')->status);
    }

    public function testStoresOneResultPerLanguage(): void
    {
        $this->insertMarch();
        $viewId = $this->saveView();

        self::assertStringContainsString('March 2024', $this->provider()->get($viewId, 'en')->summary);
        self::assertStringContainsString('März 2024', $this->provider()->get($viewId, 'de')->summary);
    }

    public function testWithholdsAResultOfTwoHospitals(): void
    {
        $this->insertCases([1 => 20], hospitals: [1, 2]);

        $analysis = $this->provider()->get($this->saveView(), 'en');

        self::assertSame(PublicAnalysisStatus::Withheld, $analysis->status);
        self::assertSame([], $analysis->chartSpecs);
        self::assertNull($analysis->table);
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('unavailableQueries')]
    public function testShowsNothingInsteadOfAnotherAnalysis(array $query): void
    {
        $this->insertMarch();

        $analysis = $this->provider()->get($this->saveView($query), 'en');

        self::assertSame(PublicAnalysisStatus::NotAllowed, $analysis->status);
        self::assertSame([], $analysis->chartSpecs);
    }

    /**
     * What the explorer replaces silently for a guest.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unavailableQueries(): iterable
    {
        yield 'cohort without hospitals: all allocations' => [['scope' => ['group' => 'hospital_cohort', 'detail' => 'urban_full']]];
        yield 'unknown state: all allocations' => [['scope' => ['group' => 'state', 'detail' => '99']]];
        yield 'unknown dispatch area: all allocations' => [['scope' => ['group' => 'dispatch_area', 'detail' => '99']]];
        yield 'unknown period: last 12 months' => [['period' => ['type' => 'last_decade', 'year' => null, 'quarter' => null, 'month' => null]]];
        yield 'metric of the hospitals: number of allocations' => [['metrics' => ['avg_beds'], 'visualMetric' => 'avg_beds']];
    }

    public function testAViewWithARemovedMetricIsNotShown(): void
    {
        $this->insertMarch();

        $viewId = $this->saveView(['metrics' => ['removed_metric'], 'visualMetric' => 'removed_metric']);

        self::assertSame(PublicAnalysisStatus::NotAllowed, $this->provider()->get($viewId, 'en')->status);
    }

    public function testReportsAPeriodWithoutCases(): void
    {
        self::assertSame(PublicAnalysisStatus::NoData, $this->provider()->get($this->saveView(), 'en')->status);
    }

    public function testAViewMadePrivateIsNoLongerShown(): void
    {
        $this->insertMarch();
        $viewId = $this->saveView();
        $this->provider()->get($viewId, 'en');

        $repository = self::getContainer()->get(SavedExplorerViewRepository::class);
        $view = $repository->find($viewId);
        self::assertInstanceOf(SavedExplorerView::class, $view);
        $view->setVisibility(AnalysisViewVisibility::Private);
        $repository->save($view);

        self::assertSame(PublicAnalysisStatus::NotAllowed, $this->provider()->get($viewId, 'en')->status);
    }

    private function provider(): PublicAnalysisProvider
    {
        return self::getContainer()->get(PublicAnalysisProvider::class);
    }

    private function insertMarch(): void
    {
        $this->insertCases([1 => 5, 2 => 4, 3 => 1]);
    }

    /**
     * @param array<int, int> $casesByUrgency cases of each hospital
     * @param list<int>       $hospitals
     */
    private function insertCases(array $casesByUrgency, array $hospitals = [1, 2, 3]): void
    {
        foreach ($hospitals as $hospital) {
            foreach ($casesByUrgency as $urgency => $cases) {
                for ($i = 0; $i < $cases; ++$i) {
                    $this->insertProjectionRow('2024-03-10 08:00:00', ['hospital_id' => $hospital, 'urgency_code' => $urgency]);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $query
     */
    private function saveView(array $query = []): int
    {
        $view = new SavedExplorerView(
            slug: null,
            title: 'Urgency in March',
            category: 'custom',
            configJson: [
                'schemaVersion' => 5,
                'dataSource' => 'allocations',
                'query' => $query + [
                    'scope' => ['group' => 'public', 'detail' => null],
                    'period' => ['type' => 'month', 'year' => 2024, 'quarter' => null, 'month' => 3],
                    'hospitalPopulation' => 'participating',
                    'referenceHospitals' => [],
                    'metrics' => ['allocation_count'],
                    'visualMetric' => 'allocation_count',
                    'measure' => null,
                    'rows' => ['dimension' => 'urgency', 'grain' => 'total'],
                    'columns' => null,
                    'filters' => [],
                ],
                'presentation' => ['chartType' => 'bar', 'tableLayout' => 'flat', 'chartRowLimit' => 'all'],
                'title' => 'Urgency in March',
            ],
            visibility: AnalysisViewVisibility::Public,
        );
        self::getContainer()->get(SavedExplorerViewRepository::class)->save($view);

        return (int) $view->getId();
    }
}
