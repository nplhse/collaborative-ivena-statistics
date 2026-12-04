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
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;

/**
 * Fixture, all in one state and dispatch area:
 * - A: Full, urban, 400 beds, participating,
 * - B: Full, rural, 200 beds, participating,
 * - C: Basic, urban, 100 beds, not participating,
 * - D: Basic, rural, 50 beds, participating, outside the scope of every test.
 *
 * Expected by hand per tier for A–C: Basic 1 hospital with 100 beds; Full 2 hospitals with 600 beds,
 * average 300, minimum 200, maximum 400. Grand total 3 hospitals.
 */
final class GenericHospitalAnalysisQueryTest extends DatabaseKernelTestCase
{
    private const array METRICS = ['hospital_count', 'sum_beds', 'avg_beds', 'min_beds', 'max_beds'];

    /** @var array{A: int, B: int, C: int, D: int} */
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

    public function testTheComparePopulationCountsEveryHospitalInItsOwnGroup(): void
    {
        $result = $this->query()->execute($this->analysis(
            'hospital_tier',
            series: 'hospital_population_group',
            mode: HospitalPopulationMode::Compare,
        ));

        self::assertSame(3, $result->grandTotal);
        self::assertSame([
            ['Basic', 'non_participating', ['hospital_count' => 1]],
            ['Basic', 'participating', ['hospital_count' => 0]],
            ['Full', 'non_participating', ['hospital_count' => 0]],
            ['Full', 'participating', ['hospital_count' => 2]],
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
        ];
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
