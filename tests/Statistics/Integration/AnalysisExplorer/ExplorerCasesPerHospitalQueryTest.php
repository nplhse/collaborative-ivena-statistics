<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Statistics\AnalysisExplorer\Application\Comparison\ExplorerCasesPerHospitalReaderInterface;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerHospitalPopulationMode;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The input of the explorer comparison rule (#1859), on PostgreSQL. March 2024: A 3 cases (urgency 1 and 2), B 2,
 * C 1; D has no case. Allocations count cases per hospital whatever the metric; the hospitals data source counts
 * every hospital of the population once, with or without cases, unless the query has allocation figures (#2821).
 */
#[ResetDatabase]
final class ExplorerCasesPerHospitalQueryTest extends KernelTestCase
{
    /** @var array<string, int> */
    private array $hospitals = [];

    protected function setUp(): void
    {
        self::bootKernel();
        foreach (['A', 'B', 'C', 'D'] as $letter) {
            $this->hospitals[$letter] = (int) HospitalFactory::createOne(['name' => 'Hospital '.$letter])->getId();
        }
        $this->insert(['A' => [1, 1, 2], 'B' => [1, 1], 'C' => [2]]);
    }

    public function testAllocationsCountTheCasesPerHospital(): void
    {
        $cases = $this->reader()->casesByHospital($this->query(AnalysisDataSourceKey::Allocations, AnalysisMetricKey::MeanTransportTime));

        self::assertSame([$this->hospitals['A'] => 3, $this->hospitals['B'] => 2, $this->hospitals['C'] => 1], $this->sorted($cases));
    }

    public function testExcludedHospitalsAndTheSeriesAreApplied(): void
    {
        $query = $this->query(AnalysisDataSourceKey::Allocations, AnalysisMetricKey::AllocationCount, excluded: [$this->hospitals['B']]);

        self::assertSame([$this->hospitals['A'] => 3, $this->hospitals['C'] => 1], $this->sorted($this->reader()->casesByHospital($query)));
    }

    public function testTheClinicalIndicatorUnpivotRunsPerHospital(): void
    {
        // No case carries a clinical resource here: the unpivot query runs and finds no contributing hospital.
        $query = $this->query(AnalysisDataSourceKey::Allocations, AnalysisMetricKey::AllocationCount);
        $query = new AnalysisQuery(
            dataSourceKey: $query->dataSourceKey,
            metricKeys: $query->metricKeys,
            visualMetricKey: $query->visualMetricKey,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::ClinicalResources),
            columnAxis: null,
            scopeCriteria: $query->scopeCriteria,
            periodBounds: $query->periodBounds,
            excludedHospitalIds: [$this->hospitals['B']],
        );

        self::assertSame([], array_filter($this->reader()->casesByHospital($query)));
    }

    public function testTransportTimeBoxPlotsCountTheHospitalsOfTheirValidValues(): void
    {
        // #2862: B and C have cases but no valid transport time; the box plot is drawn from A's 3 values only.
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE allocation_stats_projection SET arrival_at = created_at - INTERVAL '5 minutes' WHERE hospital_id IN (?, ?)",
            [$this->hospitals['B'], $this->hospitals['C']],
        );
        $query = $this->query(AnalysisDataSourceKey::Allocations, AnalysisMetricKey::TransportTimeDistribution);

        self::assertSame([$this->hospitals['A'] => 3], $this->sorted($this->reader()->casesByHospital($query)));
        self::assertSame(
            [$this->hospitals['A'] => 3, $this->hospitals['B'] => 2, $this->hospitals['C'] => 1],
            $this->sorted($this->reader()->casesByHospital($this->query(AnalysisDataSourceKey::Allocations, AnalysisMetricKey::AllocationCount))),
            'Other metrics keep all cases.',
        );
    }

    public function testTheRemainderReadOfTransportTimeBoxPlotsCountsValidValues(): void
    {
        // #2862: dispatch area 2 adds one case of A with a valid and one of D without a valid transport time.
        $this->insert(['A' => [1], 'D' => [1]], dispatchAreaId: 2);
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE allocation_stats_projection SET arrival_at = created_at - INTERVAL '5 minutes' WHERE hospital_id IN (?, ?)",
            [$this->hospitals['C'], $this->hospitals['D']],
        );
        $query = $this->query(AnalysisDataSourceKey::Allocations, AnalysisMetricKey::TransportTimeDistribution, scope: new StatisticsScopeCriteria(hospitalIds: null, dispatchAreaId: 1));

        $cases = $this->reader()->casesByHospitalWithAllAssignments($query);
        ksort($cases);

        self::assertSame([
            $this->hospitals['A'] => ['scope' => 3, 'all' => 4],
            $this->hospitals['B'] => ['scope' => 2, 'all' => 2],
        ], $cases);
    }

    public function testTheHospitalsDataSourceCountsEveryHospitalOnce(): void
    {
        $cases = $this->reader()->casesByHospital($this->query(AnalysisDataSourceKey::Hospitals, AnalysisMetricKey::MaxBeds));

        self::assertSame(array_fill_keys(array_values($this->hospitals), 1), $this->sorted($cases));
    }

    /**
     * Allocation figures of the hospitals data source: A 3, B 2, C 1; D has no allocation and is not counted (#2821).
     */
    #[DataProvider('hospitalAllocationFigures')]
    public function testHospitalAllocationFiguresCountOnlyHospitalsWithAllocations(AnalysisMetricKey $metric): void
    {
        $cases = $this->reader()->casesByHospital($this->query(AnalysisDataSourceKey::Hospitals, $metric));

        self::assertSame([$this->hospitals['A'] => 3, $this->hospitals['B'] => 2, $this->hospitals['C'] => 1], $this->sorted($cases));
    }

    /**
     * @return iterable<string, array{AnalysisMetricKey}>
     */
    public static function hospitalAllocationFigures(): iterable
    {
        yield 'average allocations' => [AnalysisMetricKey::AvgAllocationsPerHospital];
        yield 'allocations per hospital profile' => [AnalysisMetricKey::AllocationsPerHospitalDistribution];
        yield 'median transport time per hospital profile' => [AnalysisMetricKey::TransportTimePerHospitalDistribution];
    }

    public function testTheCompareModeCountsEveryHospitalInItsOwnGroup(): void
    {
        // #1859: the population groups are a series; a hospital is a cell of its own group only.
        $query = $this->query(AnalysisDataSourceKey::Hospitals, AnalysisMetricKey::HospitalCount);
        $query = new AnalysisQuery(
            dataSourceKey: $query->dataSourceKey,
            metricKeys: $query->metricKeys,
            visualMetricKey: $query->visualMetricKey,
            rowAxis: $query->rowAxis,
            columnAxis: null,
            scopeCriteria: $query->scopeCriteria,
            periodBounds: $query->periodBounds,
            hospitalPopulationMode: ExplorerHospitalPopulationMode::Compare,
        );
        $participating = self::getContainer()->get(Connection::class)->fetchAllKeyValue('SELECT id, is_participating FROM hospital');

        $cells = $this->reader()->cells($query);

        self::assertCount(4, $cells);
        foreach ($cells as $cell) {
            self::assertSame($participating[$cell['hospitalId']] ? 'participating' : 'non_participating', $cell['series']);
        }
    }

    public function testCountsTheScopeAndAllAssignmentsInOneRead(): void
    {
        // ADR 058, #2836: dispatch area 2 adds one case of A and two of D outside the scope.
        $this->insert(['A' => [1], 'D' => [1, 2]], dispatchAreaId: 2);
        $query = $this->query(AnalysisDataSourceKey::Allocations, AnalysisMetricKey::AllocationCount, scope: new StatisticsScopeCriteria(hospitalIds: null, dispatchAreaId: 1));

        $cases = $this->reader()->casesByHospitalWithAllAssignments($query);
        ksort($cases);

        self::assertSame([
            $this->hospitals['A'] => ['scope' => 3, 'all' => 4],
            $this->hospitals['B'] => ['scope' => 2, 'all' => 2],
            $this->hospitals['C'] => ['scope' => 1, 'all' => 1],
            $this->hospitals['D'] => ['scope' => 0, 'all' => 2],
        ], $cases);
    }

    public function testTheRemainderReadAppliesExcludedHospitalsAndTheClinicalIndicatorUnpivot(): void
    {
        $this->insert(['D' => [1]], dispatchAreaId: 2);
        $query = new AnalysisQuery(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::AllocationCount],
            visualMetricKey: AnalysisMetricKey::AllocationCount,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::ClinicalResources),
            columnAxis: null,
            scopeCriteria: new StatisticsScopeCriteria(hospitalIds: null, dispatchAreaId: 1),
            periodBounds: new StatisticsPeriodBounds(new \DateTimeImmutable('2024-03-01'), new \DateTimeImmutable('2024-04-01')),
            excludedHospitalIds: [$this->hospitals['B']],
        );

        $cases = $this->reader()->casesByHospitalWithAllAssignments($query);

        // No case carries a clinical resource: every hospital counts zero, and B is left out.
        self::assertArrayNotHasKey($this->hospitals['B'], $cases);
        self::assertSame([], array_filter($cases, static fn (array $counts): bool => 0 !== $counts['scope'] || 0 !== $counts['all']));
    }

    public function testTheRemainderReadIsOnlyForAllocations(): void
    {
        $this->expectException(\LogicException::class);

        $this->reader()->casesByHospitalWithAllAssignments($this->query(AnalysisDataSourceKey::Hospitals, AnalysisMetricKey::HospitalCount));
    }

    private function reader(): ExplorerCasesPerHospitalReaderInterface
    {
        return self::getContainer()->get(ExplorerCasesPerHospitalReaderInterface::class);
    }

    /**
     * @param list<int> $excluded
     */
    private function query(AnalysisDataSourceKey $source, AnalysisMetricKey $metric, array $excluded = [], ?StatisticsScopeCriteria $scope = null): AnalysisQuery
    {
        $allocations = AnalysisDataSourceKey::Allocations === $source;

        return new AnalysisQuery(
            dataSourceKey: $source,
            metricKeys: [$metric],
            visualMetricKey: $metric,
            rowAxis: $allocations ? AnalysisAxisRef::time(AnalysisDimensionGrain::Month) : AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier),
            columnAxis: $allocations ? AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency) : null,
            scopeCriteria: $scope ?? StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(new \DateTimeImmutable('2024-03-01'), new \DateTimeImmutable('2024-04-01')),
            hospitalPopulationMode: ExplorerHospitalPopulationMode::All,
            excludedHospitalIds: $excluded,
        );
    }

    /**
     * @param array<int, int> $cases
     *
     * @return array<int, int>
     */
    private function sorted(array $cases): array
    {
        ksort($cases);

        return $cases;
    }

    /**
     * @param array<string, list<int>> $urgenciesByHospital one case per entry, by hospital letter
     */
    private function insert(array $urgenciesByHospital, int $dispatchAreaId = 1): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $id = (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) FROM allocation_stats_projection');
        $date = new \DateTimeImmutable('2024-03-10 08:00:00');

        foreach ($urgenciesByHospital as $letter => $urgencies) {
            foreach ($urgencies as $urgency) {
                $connection->insert('allocation_stats_projection', [
                    'id' => ++$id,
                    'import_id' => 1,
                    'hospital_id' => $this->hospitals[$letter],
                    'state_id' => 1,
                    'dispatch_area_id' => $dispatchAreaId,
                    'speciality_id' => 1,
                    'department_id' => 1,
                    'assignment_id' => 1,
                    'indication_normalized_id' => 101,
                    'created_at' => $date->format('Y-m-d H:i:s'),
                    'arrival_at' => $date->modify('+20 minutes')->format('Y-m-d H:i:s'),
                    'created_year' => 2024,
                    'created_quarter' => 1,
                    'created_month' => 3,
                    'created_week' => (int) $date->format('W'),
                    'created_day' => 10,
                    'created_weekday' => (int) $date->format('N'),
                    'created_hour' => 8,
                    'day_time_bucket_code' => 1,
                    'shift_bucket_code' => 1,
                    'transport_time_minutes' => 20,
                    'urgency_code' => $urgency,
                ]);
            }
        }
    }
}
