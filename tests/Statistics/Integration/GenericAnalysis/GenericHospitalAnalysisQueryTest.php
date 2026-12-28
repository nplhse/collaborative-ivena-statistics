<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\GenericAnalysis;

use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\State;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisResultRow;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisDataSource;
use App\Statistics\GenericAnalysis\Domain\Enum\HospitalPopulationMode;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericHospitalAnalysisQuery;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;

/**
 * Fixture, all in one state and dispatch area:
 * - A: Full, urban, 400 beds, participating,
 * - B: Full, rural, 200 beds, participating,
 * - C: Basic, urban, 100 beds, not participating,
 * - D: Basic, rural, 50 beds, participating, outside the scope of every test,
 * - E: Full, urban, 300 beds, not participating,
 * - F: Full, rural, 150 beds, not participating.
 *
 * Unless a test sets the scope, it holds A–C. Expected by hand per tier for A–C: Basic 1 hospital with
 * 100 beds; Full 2 hospitals with 600 beds, average 300, minimum 200, maximum 400. Grand total 3 hospitals.
 *
 * Population group tests use A, B, C, E and F with allocations A 5, B 3, C none, E 2, F 4. A query with allocation
 * figures counts only hospitals with allocations in the period, for every metric (#2821): C drops out.
 */
final class GenericHospitalAnalysisQueryTest extends DatabaseKernelTestCase
{
    use InsertsProjectionRowsTrait;

    private const array METRICS = ['hospital_count', 'sum_beds', 'avg_beds', 'min_beds', 'max_beds'];

    private const array GROUP_METRICS = ['hospital_count', 'sum_beds', 'total_allocations', 'avg_allocations_per_hospital', 'min_allocations', 'max_allocations'];

    /** @var array{A: int, B: int, C: int, D: int, E: int, F: int} */
    private array $hospitals;

    public function testStructuralMetricsArePerBucket(): void
    {
        $result = $this->query()->execute($this->analysis('hospital_tier', metricKeys: self::METRICS));

        self::assertSame(3, $result->grandTotal);
        self::assertSame(AnalysisDataSource::Hospitals, $result->dataSource);
        self::assertSame([
            ['Basic', null, ['hospital_count' => 1, 'sum_beds' => 100, 'avg_beds' => 100.0, 'min_beds' => 100, 'max_beds' => 100]],
            ['Full', null, ['hospital_count' => 2, 'sum_beds' => 600, 'avg_beds' => 300.0, 'min_beds' => 200, 'max_beds' => 400]],
        ], $this->rows($result->rows));
    }

    public function testASeriesSplitsEveryBucket(): void
    {
        $result = $this->query()->execute($this->analysis('hospital_tier', series: 'hospital_location'));

        self::assertSame([
            ['Basic', 'Urban', ['hospital_count' => 1]],
            ['Full', 'Rural', ['hospital_count' => 1]],
            ['Full', 'Urban', ['hospital_count' => 1]],
        ], $this->rows($result->rows));
    }

    public function testTheParticipatingPopulationLeavesOutNonParticipatingHospitals(): void
    {
        $result = $this->query()->execute($this->analysis('hospital_tier', mode: HospitalPopulationMode::Participating));

        self::assertSame(2, $result->grandTotal);
        self::assertSame([['Full', null, ['hospital_count' => 2]]], $this->rows($result->rows));
    }

    /**
     * Full participating: A and B, 600 beds, 5 + 3 = 8 allocations, average 4, minimum 3, maximum 5.
     * Full not participating: E and F, 450 beds, 2 + 4 = 6 allocations, average 3, minimum 2, maximum 4.
     * Basic not participating: C has no allocations and drops out (#2821). No participating Basic hospital is in scope.
     */
    public function testTheComparePopulationComputesEveryMetricOnlyOverTheHospitalsOfItsGroup(): void
    {
        $this->insertGroupAllocations();

        $result = $this->query()->execute($this->analysis(
            'hospital_tier',
            series: 'hospital_population_group',
            metricKeys: self::GROUP_METRICS,
            mode: HospitalPopulationMode::Compare,
            hospitalIds: $this->groupScope(),
        ));

        self::assertSame(4, $result->grandTotal);
        self::assertSame([
            ['Full', 'non_participating', ['hospital_count' => 2, 'sum_beds' => 450, 'total_allocations' => 6, 'avg_allocations_per_hospital' => 3.0, 'min_allocations' => 2, 'max_allocations' => 4]],
            ['Full', 'participating', ['hospital_count' => 2, 'sum_beds' => 600, 'total_allocations' => 8, 'avg_allocations_per_hospital' => 4.0, 'min_allocations' => 3, 'max_allocations' => 5]],
        ], $this->rows($result->rows));
    }

    /**
     * Participating: A and B, 600 beds, 8 allocations, average 4, minimum 3, maximum 5.
     * Not participating: E and F, 450 beds, 2 + 4 = 6 allocations, average 3, minimum 2, maximum 4. C has no
     * allocations and is not counted, also not in the hospital count and the beds (#2821).
     */
    public function testThePopulationGroupDimensionWorksWithoutTheCompareMode(): void
    {
        $this->insertGroupAllocations();

        $result = $this->query()->execute($this->analysis(
            'hospital_population_group',
            metricKeys: self::GROUP_METRICS,
            hospitalIds: $this->groupScope(),
        ));

        self::assertSame(4, $result->grandTotal);
        self::assertSame([
            ['non_participating', null, ['hospital_count' => 2, 'sum_beds' => 450, 'total_allocations' => 6, 'avg_allocations_per_hospital' => 3.0, 'min_allocations' => 2, 'max_allocations' => 4]],
            ['participating', null, ['hospital_count' => 2, 'sum_beds' => 600, 'total_allocations' => 8, 'avg_allocations_per_hospital' => 4.0, 'min_allocations' => 3, 'max_allocations' => 5]],
        ], $this->rows($result->rows));
    }

    public function testCasesPerHospitalListEveryHospitalOnceWithItsBucket(): void
    {
        $rows = $this->query()->casesPerHospital($this->analysis('hospital_tier'));

        self::assertSame([
            ['bucket' => 'Basic', 'series' => null, 'hospitalId' => $this->hospitals['C'], 'cases' => 1],
            ['bucket' => 'Full', 'series' => null, 'hospitalId' => min($this->hospitals['A'], $this->hospitals['B']), 'cases' => 1],
            ['bucket' => 'Full', 'series' => null, 'hospitalId' => max($this->hospitals['A'], $this->hospitals['B']), 'cases' => 1],
        ], $rows);
    }

    /**
     * With an allocation figure, cases are the allocations in the period: A 5, B 3; C has none and is not listed (#2821).
     */
    public function testCasesPerHospitalWithAllocationFiguresListOnlyHospitalsWithAllocations(): void
    {
        $this->insertGroupAllocations();

        $rows = $this->query()->casesPerHospital($this->analysis('hospital_tier', metricKeys: ['total_allocations']));

        $cases = array_column($rows, 'cases', 'hospitalId');
        ksort($cases);
        $expected = [$this->hospitals['A'] => 5, $this->hospitals['B'] => 3];
        ksort($expected);
        self::assertSame($expected, $cases);
    }

    public function testCasesPerHospitalInTheComparePopulationListEveryHospitalOnlyInItsOwnGroup(): void
    {
        $rows = $this->query()->casesPerHospital($this->analysis(
            'hospital_tier',
            series: 'hospital_population_group',
            mode: HospitalPopulationMode::Compare,
        ));

        self::assertEqualsCanonicalizing([
            ['bucket' => 'Basic', 'series' => 'non_participating', 'hospitalId' => $this->hospitals['C'], 'cases' => 1],
            ['bucket' => 'Full', 'series' => 'participating', 'hospitalId' => $this->hospitals['A'], 'cases' => 1],
            ['bucket' => 'Full', 'series' => 'participating', 'hospitalId' => $this->hospitals['B'], 'cases' => 1],
        ], $rows);
    }

    public function testAnEmptyHospitalScopeGivesAnEmptyResultWithoutQuerying(): void
    {
        $query = $this->analysis('hospital_tier', hospitalIds: []);

        $result = $this->query()->execute($query);

        self::assertSame([], $result->rows);
        self::assertSame(0, $result->grandTotal);
        self::assertSame(['hospital_count'], $result->metricKeys);
        self::assertSame(AnalysisDataSource::Hospitals, $result->dataSource);
        self::assertSame([], $this->query()->casesPerHospital($query));
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        $user = UserFactory::createOne();
        $state = StateFactory::createOne(['name' => 'Hospital Analysis State']);
        $area = DispatchAreaFactory::createOne(['name' => 'Hospital Analysis Area', 'state' => $state]);
        $this->hospitals = [
            'A' => $this->hospital('A', HospitalTier::FULL, HospitalLocation::URBAN, 400, true, $state, $area, $user),
            'B' => $this->hospital('B', HospitalTier::FULL, HospitalLocation::RURAL, 200, true, $state, $area, $user),
            'C' => $this->hospital('C', HospitalTier::BASIC, HospitalLocation::URBAN, 100, false, $state, $area, $user),
            'D' => $this->hospital('D', HospitalTier::BASIC, HospitalLocation::RURAL, 50, true, $state, $area, $user),
            'E' => $this->hospital('E', HospitalTier::FULL, HospitalLocation::URBAN, 300, false, $state, $area, $user),
            'F' => $this->hospital('F', HospitalTier::FULL, HospitalLocation::RURAL, 150, false, $state, $area, $user),
        ];
    }

    private function insertGroupAllocations(): void
    {
        foreach (['A' => 5, 'B' => 3, 'E' => 2, 'F' => 4] as $hospital => $count) {
            for ($i = 0; $i < $count; ++$i) {
                $this->insertProjectionRow('2026-03-02 10:00:00', ['hospital_id' => $this->hospitals[$hospital]]);
            }
        }
    }

    /**
     * @return list<int>
     */
    private function groupScope(): array
    {
        return [$this->hospitals['A'], $this->hospitals['B'], $this->hospitals['C'], $this->hospitals['E'], $this->hospitals['F']];
    }

    private function query(): GenericHospitalAnalysisQuery
    {
        return self::getContainer()->get(GenericHospitalAnalysisQuery::class);
    }

    /**
     * @param list<string>   $metricKeys
     * @param list<int>|null $hospitalIds
     */
    private function analysis(
        string $primary,
        ?string $series = null,
        array $metricKeys = [],
        HospitalPopulationMode $mode = HospitalPopulationMode::All,
        ?array $hospitalIds = null,
    ): AnalysisQuery {
        return new AnalysisQuery(
            primaryDimensionKey: $primary,
            scopeCriteria: new StatisticsScopeCriteria($hospitalIds ?? [$this->hospitals['A'], $this->hospitals['B'], $this->hospitals['C']]),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: $series,
            metricKeys: $metricKeys,
            dataSource: AnalysisDataSource::Hospitals,
            hospitalPopulationMode: $mode,
        );
    }

    private function hospital(
        string $name,
        HospitalTier $tier,
        HospitalLocation $location,
        int $beds,
        bool $participating,
        State $state,
        DispatchArea $area,
        object $user,
    ): int {
        $hospital = HospitalFactory::createOne([
            'name' => 'Hospital Analysis '.$name,
            'tier' => $tier,
            'location' => $location,
            'beds' => $beds,
            'isParticipating' => $participating,
            'state' => $state,
            'dispatchArea' => $area,
            'owner' => $user,
            'createdBy' => $user,
        ]);

        return (int) $hospital->getId();
    }

    /**
     * @param list<AnalysisResultRow> $rows
     *
     * @return list<array{int|string|float|null, int|string|float|null, array<string, int|float|null>}>
     */
    private function rows(array $rows): array
    {
        return array_map(static fn (AnalysisResultRow $row): array => [$row->bucket, $row->series, $row->metrics], $rows);
    }
}
