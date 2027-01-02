<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\GenericAnalysis;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Hospital;
use App\Import\Domain\Entity\Import;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery as ExplorerAnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Infrastructure\Query\AllocationsDistributionQuery;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisFilter;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisQuery;
use App\Statistics\GenericAnalysis\Domain\DTO\AnalysisResultRow;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisFilterOperator;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAllocationAnalysisQuery;
use App\Tests\Support\Encounter\EncounterAllocationFixtures;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Statistics\PluginAnalysisSupport;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Dimensions of the test plugin "inpatient_stay" over six allocations of one hospital (ADR 059):
 *
 * - 1 has no encounter: not linked.
 * - 2 has an encounter without a stay: not linked.
 * - 3 has a stay of 2 days: linked, under 3 days.
 * - 4 has a stay of 5 days: linked, 3 to 7 days.
 * - 5 has a stay that ends before it starts: linked, length of stay missing.
 * - 6 is assigned to an encounter of another hospital that has a stay: not linked, as the hospitals differ.
 *
 * Expected by hand: linked 3, not linked 3 (linkage rate 50 %); length of stay under 3 days 1, 3 to 7 days 1,
 * the four allocations without a valid class are left out. The measure "length of stay" keeps the two valid values,
 * 2880 and 7200 minutes (stay 5 is −60 minutes): n 2, minimum 2880, median 5040, maximum 7200.
 */
#[ResetDatabase]
final class PluginDimensionAnalysisTest extends KernelTestCase
{
    use EncounterAllocationFixtures;
    use EncounterDataFixtures;
    use PluginAnalysisSupport;

    private Hospital $hospital;

    public function testTheLinkageDimensionCountsEveryAllocation(): void
    {
        self::bootKernel();
        $this->seedFixture();

        $result = $this->execute('inpatient_stay.linkage');

        self::assertSame(6, $result['total']);
        self::assertSame(['linked' => 3, 'not_linked' => 3], $result['counts']);
    }

    public function testAFactDimensionLeavesOutAllocationsWithoutAValidValue(): void
    {
        self::bootKernel();
        $this->seedFixture();

        $result = $this->execute('inpatient_stay.length_of_stay_class');

        self::assertSame(2, $result['total']);
        self::assertSame(['3_to_7_days' => 1, 'under_3_days' => 1], $result['counts']);
    }

    public function testAMeasureBoxPlotKeepsOnlyTheValidValuesOfTheHospitalsEncounters(): void
    {
        self::bootKernel();
        $this->seedFixture();

        $rows = self::getContainer()->get(AllocationsDistributionQuery::class)->execute(new ExplorerAnalysisQuery(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::MeasureDistribution],
            visualMetricKey: AnalysisMetricKey::MeasureDistribution,
            rowAxis: AnalysisAxisRef::breakdown('inpatient_stay.linkage'),
            columnAxis: null,
            scopeCriteria: new StatisticsScopeCriteria([(int) $this->hospital->getId()]),
            periodBounds: new StatisticsPeriodBounds(null),
            measureKey: 'inpatient_stay.length_of_stay',
        ));

        self::assertCount(1, $rows);
        self::assertSame('linked', $rows[0]->bucket);
        $boxPlot = $rows[0]->boxPlot;
        self::assertNotNull($boxPlot);
        self::assertSame(2, $boxPlot->count);
        self::assertEqualsWithDelta(2880.0, $boxPlot->minimum, 0.001);
        self::assertEqualsWithDelta(5040.0, $boxPlot->median, 0.001);
        self::assertEqualsWithDelta(7200.0, $boxPlot->maximum, 0.001);
    }

    /**
     * The population of a plugin filter: linked 3 (allocations 3, 4 and 5), under 3 days 1 (allocation 3). The box plot
     * of the measure then holds only the 2880 minutes of allocation 3.
     */
    public function testAPluginFilterRestrictsTheResultTheCasesPerHospitalAndTheBoxPlotAlike(): void
    {
        self::bootKernel();
        $this->seedFixture();
        $linked = new AnalysisFilter('inpatient_stay.linkage', AnalysisFilterOperator::Equals, 'linked');
        $short = new AnalysisFilter('inpatient_stay.length_of_stay_class', AnalysisFilterOperator::Equals, 'under_3_days');

        self::assertSame(['total' => 3, 'counts' => ['1' => 3]], $this->execute('urgency', [$linked]));
        self::assertSame(['total' => 1, 'counts' => ['1' => 1]], $this->execute('urgency', [$short]));
        self::assertSame(['total' => 1, 'counts' => ['linked' => 1]], $this->execute('inpatient_stay.linkage', [$short]));

        $hospitalId = (int) $this->hospital->getId();
        self::assertSame([$hospitalId => 1], self::getContainer()->get(GenericAllocationAnalysisQuery::class)->casesByHospital($this->query('urgency', [$short])));

        $rows = self::getContainer()->get(AllocationsDistributionQuery::class)->execute(new ExplorerAnalysisQuery(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::MeasureDistribution],
            visualMetricKey: AnalysisMetricKey::MeasureDistribution,
            rowAxis: AnalysisAxisRef::breakdown('urgency'),
            columnAxis: null,
            scopeCriteria: new StatisticsScopeCriteria([$hospitalId]),
            periodBounds: new StatisticsPeriodBounds(null),
            filters: [$short],
            measureKey: 'inpatient_stay.length_of_stay',
        ));
        self::assertCount(1, $rows);
        self::assertSame(1, $rows[0]->boxPlot?->count);
        self::assertEqualsWithDelta(2880.0, $rows[0]->boxPlot->median, 0.001);
    }

    /**
     * The data basis over the six allocations: every one has a linkage value, 3 and 4 have a length-of-stay class. The
     * filter "linked" leaves the allocations 3, 4 and 5 in the total. The measure is valid for 3 and 4.
     */
    public function testTheDataBasisCountsTheAllocationsWithAValidValueOnEveryAxis(): void
    {
        self::bootKernel();
        $this->seedFixture();
        $linked = new AnalysisFilter('inpatient_stay.linkage', AnalysisFilterOperator::Equals, 'linked');
        $lengthOfStay = 'inpatient_stay.length_of_stay_class';

        self::assertSame(['total' => 6, 'included' => 6, 'all' => 6], $this->dataBasis($this->query('inpatient_stay.linkage', [])));
        self::assertSame(['total' => 6, 'included' => 2, 'all' => 6], $this->dataBasis($this->query($lengthOfStay, [])));
        self::assertSame(['total' => 6, 'included' => 2, 'all' => 6], $this->dataBasis($this->query('urgency', [], $lengthOfStay)));
        self::assertSame(['total' => 3, 'included' => 2, 'all' => 3], $this->dataBasis($this->query($lengthOfStay, [$linked])));
        self::assertSame(['total' => 6, 'included' => 2, 'all' => 6], $this->dataBasis($this->query('urgency', [])->withMeasure('inpatient_stay.length_of_stay')));
    }

    /**
     * Two plugin dimensions, counted with the test support that plugins use: allocation 3 stays under 3 days, 4 stays 3
     * to 7 days; the other four have no value on both axes.
     */
    public function testTwoPluginDimensionsCountOnlyTheAllocationsWithBothValues(): void
    {
        self::bootKernel();
        $this->seedFixture();

        $counts = $this->countAllocationsByTwo($this->hospital, 'inpatient_stay.linkage', 'inpatient_stay.length_of_stay_class');
        $basis = $this->dataBasisOf($this->hospital, 'inpatient_stay.linkage', 'inpatient_stay.length_of_stay_class');

        self::assertEqualsCanonicalizing(['linked' => ['3_to_7_days' => 1, 'under_3_days' => 1]], $counts);
        self::assertSame(['total' => 6, 'included' => 2], $basis);
    }

    /**
     * @return array{total: int, included: int, all: int}|null
     */
    private function dataBasis(AnalysisQuery $query): ?array
    {
        return self::getContainer()->get(GenericAllocationAnalysisQuery::class)->dataBasis($query, false)[(int) $this->hospital->getId()] ?? null;
    }

    /**
     * @param list<AnalysisFilter> $filters
     */
    private function query(string $dimensionKey, array $filters, ?string $seriesKey = null): AnalysisQuery
    {
        return new AnalysisQuery(
            primaryDimensionKey: $dimensionKey,
            scopeCriteria: new StatisticsScopeCriteria([(int) $this->hospital->getId()]),
            periodBounds: new StatisticsPeriodBounds(null),
            seriesDimensionKey: $seriesKey,
            filters: $filters,
        );
    }

    /**
     * @param list<AnalysisFilter> $filters
     *
     * @return array{total: int, counts: array<string, int>}
     */
    private function execute(string $dimensionKey, array $filters = []): array
    {
        $query = self::getContainer()->get(GenericAllocationAnalysisQuery::class);
        $result = $query->execute($this->query($dimensionKey, $filters));

        $counts = [];
        foreach ($result->rows as $row) {
            self::assertInstanceOf(AnalysisResultRow::class, $row);
            $counts[(string) $row->bucket] = $row->countValue();
        }

        return ['total' => $result->grandTotal, 'counts' => $counts];
    }

    private function seedFixture(): void
    {
        $this->hospital = $this->encounterHospital();
        $other = $this->encounterHospital();
        $allocations = $this->encounterImport($this->hospital, 'allocations');
        $visits = $this->encounterImport($this->hospital, 'visits');
        $otherVisits = $this->encounterImport($other, 'visits');

        $this->projected($this->allocationAt($this->hospital, $allocations, '08:00'));

        $withoutStay = $this->projected($this->allocationAt($this->hospital, $allocations, '08:10'));
        $this->assign($withoutStay, $this->insertTestVisit($this->hospital, $visits, 'two', 'two'));

        foreach ([['three', '2026-10-14 10:00'], ['four', '2026-10-17 10:00'], ['five', '2026-10-12 09:00']] as [$case, $dischargedAt]) {
            $allocation = $this->projected($this->allocationAt($this->hospital, $allocations, '08:20'));
            $encounter = $this->insertTestVisit($this->hospital, $visits, $case, $case);
            $this->assign($allocation, $encounter);
            $this->stay($this->hospital, $visits, $case, $encounter, $dischargedAt);
        }

        $foreign = $this->projected($this->allocationAt($this->hospital, $allocations, '08:30'));
        $foreignEncounter = $this->insertTestVisit($other, $otherVisits, 'six', 'six');
        $this->assign($foreign, $foreignEncounter);
        $this->stay($other, $otherVisits, 'six', $foreignEncounter, '2026-10-13 10:00');
    }

    private function assign(Allocation $allocation, int $encounterId): void
    {
        // Set directly: the core assignment refuses an encounter of another hospital, the query must not rely on it.
        $this->connection()->executeStatement('UPDATE encounter SET allocation_id = ? WHERE id = ?', [$allocation->getId(), $encounterId]);
    }

    private function stay(Hospital $hospital, Import $import, string $stay, int $encounterId, string $dischargedAt): void
    {
        $this->connection()->executeStatement(
            'INSERT INTO test_inpatient_stay (hospital_id, key_generation, import_id, encounter_id, stay_fingerprint, case_key, admitted_at, discharge_diagnosis, discharged_at)
             VALUES (?, 1, ?, ?, ?, ?, ?, NULL, ?)',
            [$hospital->getId(), $import->getId(), $encounterId, hash('sha256', 'stay|'.$stay), hash('sha256', 'case|'.$stay), '2026-10-12 10:00', $dischargedAt],
        );
    }

    private function projected(Allocation $allocation): Allocation
    {
        $at = $allocation->getCreatedAt();
        self::assertNotNull($at);
        $this->connection()->insert('allocation_stats_projection', [
            'id' => $allocation->getId(),
            'import_id' => $allocation->getImport()?->getId(),
            'hospital_id' => $this->hospital->getId(),
            'state_id' => 1,
            'dispatch_area_id' => 1,
            'speciality_id' => 1,
            'department_id' => 1,
            'assignment_id' => 1,
            'created_at' => $at->format('Y-m-d H:i:s'),
            'arrival_at' => $at->modify('+30 minutes')->format('Y-m-d H:i:s'),
            'created_year' => (int) $at->format('Y'),
            'created_quarter' => intdiv((int) $at->format('n') - 1, 3) + 1,
            'created_month' => (int) $at->format('n'),
            'created_week' => (int) $at->format('W'),
            'created_day' => (int) $at->format('j'),
            'created_weekday' => (int) $at->format('N'),
            'created_hour' => (int) $at->format('G'),
            'day_time_bucket_code' => 1,
            'shift_bucket_code' => 1,
            'transport_time_minutes' => 30,
            'urgency_code' => 1,
        ]);

        return $allocation;
    }

    private function connection(): Connection
    {
        return $this->encounterEntityManager()->getConnection();
    }
}
