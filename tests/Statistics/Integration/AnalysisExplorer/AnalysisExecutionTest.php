<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Statistics\AnalysisExplorer\Application\AnalysisExecution;
use App\Statistics\AnalysisExplorer\Application\DefaultAnalysisViewFactory;
use App\Statistics\AnalysisExplorer\Application\ExplorerAnalysisQueryFactory;
use App\Statistics\AnalysisExplorer\Application\ExplorerConfigMapper;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\UI\Twig\Components\EmbeddedAnalysisChart;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AnalysisExecutionTest extends KernelTestCase
{
    use InsertsProjectionRowsTrait;

    public function testForbiddenHospitalScopeDoesNotRunThatHospitalsData(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $config = self::getContainer()->get(DefaultAnalysisViewFactory::class)->createDefault(new StatisticsFilter(
            scope: StatisticsFilterScope::Hospital,
            hospitalId: 999999,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        ));

        $result = self::getContainer()->get(AnalysisExecution::class)->execute($config, $user);

        self::assertSame('scope_forbidden', $result->emptyReason);
        self::assertSame([], $result->result->rows);
        self::assertFalse($result->hasChart);

        $anonymous = self::getContainer()->get(AnalysisExecution::class)->execute($config, null);
        self::assertSame('scope_forbidden', $anonymous->emptyReason);
        self::assertSame([], $anonymous->result->rows);
    }

    /** #3272: only administrators may break an analysis down by hospital; the viewer decides, not who is signed in. */
    public function testRunsForTheGivenViewerAndNotForTheSignedInUser(): void
    {
        self::bootKernel();
        $admin = UserFactory::createOne(['roles' => ['ROLE_ADMIN']]);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        $config = self::getContainer()->get(DefaultAnalysisViewFactory::class)->createDefault(new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        ))->withAxes(AnalysisAxisRef::breakdown(AnalysisDimensionKey::Hospital->value), null);
        $execution = self::getContainer()->get(AnalysisExecution::class);

        self::assertSame('hospital', $execution->execute($config, $admin)->config->rowAxis->dimensionKey);
        self::assertSame('time', $execution->execute($config, null)->config->rowAxis->dimensionKey);
    }

    public function testMyHospitalsScopeResolvesForTheCurrentViewer(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['roles' => ['ROLE_USER']]);
        $config = self::getContainer()->get(DefaultAnalysisViewFactory::class)->createDefault(new StatisticsFilter(
            scope: StatisticsFilterScope::MyHospitals,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        ));

        $query = self::getContainer()->get(ExplorerAnalysisQueryFactory::class)->create($config, $user);

        self::assertSame([], $query->scopeCriteria->hospitalIds);
    }

    /**
     * #3286: resuscitation bay × CPR. Hospitals A, B and C have 40 cases each with both; hospital D has one case with
     * neither, whose box would show its transport time of 73 minutes.
     */
    public function testABoxPlotOfYesNoCharacteristicsHidesTheCellOfOneCase(): void
    {
        self::bootKernel();
        foreach (['A', 'B', 'C'] as $letter) {
            $hospital = (int) HospitalFactory::createOne(['name' => 'Hospital '.$letter])->getId();
            for ($i = 0; $i < 40; ++$i) {
                $this->insertProjectionRow('2024-03-10 08:00:00', ['hospital_id' => $hospital, 'requires_resus' => true, 'is_cpr' => true]);
            }
        }
        $this->insertProjectionRow('2024-03-10 08:00:00', [
            'hospital_id' => (int) HospitalFactory::createOne(['name' => 'Hospital D'])->getId(),
            'requires_resus' => false,
            'is_cpr' => false,
            'transport_time_minutes' => 73,
        ]);
        $config = self::getContainer()->get(ExplorerConfigMapper::class)->viewConfigFromState([
            'schemaVersion' => 5,
            'dataSource' => 'allocations',
            'query' => [
                'scope' => ['group' => 'public', 'detail' => null],
                'period' => ['type' => 'year', 'year' => 2024, 'quarter' => null, 'month' => null],
                'metrics' => ['transport_time_distribution'],
                'visualMetric' => 'transport_time_distribution',
                'rows' => ['dimension' => 'resus', 'grain' => 'total'],
                'columns' => ['dimension' => 'cpr', 'grain' => 'total'],
                'filters' => [],
            ],
            'presentation' => ['chartType' => 'box_plot', 'tableLayout' => 'flat'],
            'title' => '',
        ], null);

        $execution = self::getContainer()->get(AnalysisExecution::class)->execute($config, null);

        self::assertNull($execution->emptyReason);
        self::assertSame(
            [['0', '0', null], ['1', '1', null]],
            array_map(static fn (AnalysisResultRow $row): array => [$row->bucket, $row->seriesKey, $row->boxPlot], $execution->result->rows),
            'The cell of the 120 cases is hidden as well: it would give the single case away.',
        );
        self::assertSame('< 3 hospitals', $execution->result->suppressedLabel('0', '0'));
        self::assertNotSame('', $execution->result->rows[0]->bucketLabel, 'The bucket has its label "No".');
    }

    /** #3303: two allocations without a secondary indication in 2024, none at all in 2023. */
    public function testAnEmptyResultTellsMissingValuesFromMissingAllocations(): void
    {
        self::bootKernel();
        $hospital = HospitalFactory::createOne();
        $owner = $hospital->getOwner();
        $this->insertProjectionRow('2024-03-10 08:00:00', ['hospital_id' => (int) $hospital->getId()]);
        $this->insertProjectionRow('2024-03-11 08:00:00', ['hospital_id' => (int) $hospital->getId()]);

        $reasonIn = static function (int $year) use ($hospital, $owner): ?string {
            $config = self::getContainer()->get(ExplorerConfigMapper::class)->viewConfigFromState([
                'schemaVersion' => 5,
                'dataSource' => 'allocations',
                'query' => [
                    'scope' => ['group' => 'hospital', 'detail' => (string) $hospital->getId()],
                    'period' => ['type' => 'year', 'year' => $year, 'quarter' => null, 'month' => null],
                    'metrics' => ['allocation_count'],
                    'visualMetric' => 'allocation_count',
                    'rows' => ['dimension' => 'secondary_indication', 'grain' => 'total'],
                    'columns' => null,
                    'filters' => [],
                ],
                'presentation' => ['chartType' => 'bar', 'tableLayout' => 'flat'],
                'title' => '',
            ], $owner);

            return self::getContainer()->get(AnalysisExecution::class)->execute($config, $owner)->emptyReason;
        };

        self::assertSame('no_values', $reasonIn(2024));
        self::assertSame('no_data', $reasonIn(2023));
    }

    public function testEmbeddedAgeGroupChartUsesAllocationCount(): void
    {
        self::bootKernel();
        $component = self::getContainer()->get(EmbeddedAnalysisChart::class);
        $component->statisticsFilter = new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        );

        $view = $component->view();
        $config = new \ReflectionMethod($component, 'config')->invoke($component);

        self::assertSame(AnalysisDimensionKey::AgeGroup->value, $config->rowAxis->dimensionKey);
        self::assertSame(AnalysisMetricKey::AllocationCount, $config->visualMetricKey);
        self::assertSame([AnalysisMetricKey::AllocationCount], $config->metricKeys);
        self::assertSame(ChartPresentationType::Bar, $config->presentation->chartType);
        self::assertNull($config->columnAxis);
        self::assertStringContainsString('age-group-distribution', $view['explorerUrl']);
        self::assertStringContainsString('usePageScope=1', $view['explorerUrl']);
        self::assertSame('bar', $view['defaultChartType']);
        self::assertSame($view, $component->view());
    }
}
