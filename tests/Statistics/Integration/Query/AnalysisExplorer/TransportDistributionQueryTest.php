<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\AnalysisExplorer;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\AnalysisExplorer\Application\ExplorerAllocationAnalysisExecutor;
use App\Statistics\AnalysisExplorer\Application\ExplorerHospitalAnalysisExecutor;
use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisResultRow;
use App\Statistics\AnalysisExplorer\Domain\DTO\BoxPlotStats;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerHospitalPopulationMode;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class TransportDistributionQueryTest extends KernelTestCase
{
    public function testHospitalTransportTimeDistributionSummarisesOneValuePerHospital(): void
    {
        $this->seedAllocationsWithTransportTimes();

        $rows = self::getContainer()->get(ExplorerHospitalAnalysisExecutor::class)->execute(new AnalysisQuery(
            dataSourceKey: AnalysisDataSourceKey::Hospitals,
            metricKeys: [AnalysisMetricKey::TransportTimePerHospitalDistribution],
            visualMetricKey: AnalysisMetricKey::TransportTimePerHospitalDistribution,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier->value),
            columnAxis: null,
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            hospitalPopulationMode: ExplorerHospitalPopulationMode::Participating,
        ));

        // One value per hospital: hospital 1 has 30 minutes (median of 10–50), hospital 2 has 60 minutes.
        // [bucket, series, metric value, [count, min, p25, median, p75, max]]
        self::assertSame(
            [['Full', null, 45.0, [2, 30.0, 37.5, 45.0, 52.5, 60.0]]],
            $this->summary($rows, AnalysisMetricKey::TransportTimePerHospitalDistribution),
        );
    }

    public function testAllocationTransportTimeDistributionPerUrgency(): void
    {
        $this->seedAllocationsWithTransportTimes();

        $rows = self::getContainer()->get(ExplorerAllocationAnalysisExecutor::class)->execute(new AnalysisQuery(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::TransportTimeDistribution],
            visualMetricKey: AnalysisMetricKey::TransportTimeDistribution,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value),
            columnAxis: null,
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
        ));

        // Urgency codes: 1 emergency (10, 20, 30), 2 inpatient (40, 50), 3 outpatient (60); quartiles are interpolated.
        self::assertSame([
            ['1', null, 20.0, [3, 10.0, 15.0, 20.0, 25.0, 30.0]],
            ['2', null, 45.0, [2, 40.0, 42.5, 45.0, 47.5, 50.0]],
            ['3', null, 60.0, [1, 60.0, 60.0, 60.0, 60.0, 60.0]],
        ], $this->summary($rows, AnalysisMetricKey::TransportTimeDistribution));
    }

    public function testAllocationTransportTimeDistributionWithColumnAxis(): void
    {
        $this->seedAllocationsWithTransportTimes();

        $rows = self::getContainer()->get(ExplorerAllocationAnalysisExecutor::class)->execute(new AnalysisQuery(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::TransportTimeDistribution],
            visualMetricKey: AnalysisMetricKey::TransportTimeDistribution,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value),
            columnAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value),
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
        ));

        // Gender codes: 1 male, 2 female, 3 other; each urgency has a single gender in the fixture.
        self::assertSame([
            ['1', '1', 20.0, [3, 10.0, 15.0, 20.0, 25.0, 30.0]],
            ['2', '2', 45.0, [2, 40.0, 42.5, 45.0, 47.5, 50.0]],
            ['3', '3', 60.0, [1, 60.0, 60.0, 60.0, 60.0, 60.0]],
        ], $this->summary($rows, AnalysisMetricKey::TransportTimeDistribution));
    }

    public function testAllocationTransportTimeDistributionPerClinicalResource(): void
    {
        $this->seedAllocationsWithTransportTimes();

        $rows = self::getContainer()->get(ExplorerAllocationAnalysisExecutor::class)->execute(new AnalysisQuery(
            dataSourceKey: AnalysisDataSourceKey::Allocations,
            metricKeys: [AnalysisMetricKey::TransportTimeDistribution],
            visualMetricKey: AnalysisMetricKey::TransportTimeDistribution,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::ClinicalResources->value),
            columnAxis: null,
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
        ));

        // #2913: one value per allocation and indicator it has, as the count does. Cath lab: 20, 40; resus: 10, 20, 60.
        self::assertSame([
            ['cathlab', null, 30.0, [2, 20.0, 25.0, 30.0, 35.0, 40.0]],
            ['resus', null, 20.0, [3, 10.0, 15.0, 20.0, 40.0, 60.0]],
        ], $this->summary($rows, AnalysisMetricKey::TransportTimeDistribution));
    }

    public function testHospitalBedsDistributionCompareMode(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne();
        $state = StateFactory::createOne(['createdBy' => $user]);
        $area = DispatchAreaFactory::createOne(['state' => $state]);
        HospitalFactory::createOne([
            'tier' => HospitalTier::FULL,
            'isParticipating' => true,
            'beds' => 100,
            'state' => $state,
            'dispatchArea' => $area,
        ]);
        HospitalFactory::createOne([
            'tier' => HospitalTier::BASIC,
            'isParticipating' => false,
            'beds' => 40,
            'state' => $state,
            'dispatchArea' => $area,
        ]);

        $executor = self::getContainer()->get(ExplorerHospitalAnalysisExecutor::class);
        $rows = $executor->execute(new AnalysisQuery(
            dataSourceKey: AnalysisDataSourceKey::Hospitals,
            metricKeys: [AnalysisMetricKey::BedsDistribution],
            visualMetricKey: AnalysisMetricKey::BedsDistribution,
            rowAxis: AnalysisAxisRef::breakdown(AnalysisDimensionKey::HospitalTier->value),
            columnAxis: null,
            scopeCriteria: StatisticsScopeCriteria::public(),
            periodBounds: new StatisticsPeriodBounds(null),
            hospitalPopulationMode: ExplorerHospitalPopulationMode::Compare,
        ));

        // Compare mode splits the tiers into participating and non-participating hospitals.
        self::assertSame([
            ['Basic', 'non_participating', 40.0, [1, 40.0, 40.0, 40.0, 40.0, 40.0]],
            ['Full', 'participating', 100.0, [1, 100.0, 100.0, 100.0, 100.0, 100.0]],
        ], $this->summary($rows, AnalysisMetricKey::BedsDistribution));
    }

    /**
     * Two participating full-care hospitals:
     *  - hospital 1: emergency/male with 10 (resus), 20 (resus, cath lab) and 30 minutes, inpatient/female with 40
     *    (cath lab) and 50 minutes;
     *  - hospital 2: outpatient/other with 60 minutes (resus).
     */
    private function seedAllocationsWithTransportTimes(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne();
        $state = StateFactory::createOne(['createdBy' => $user]);
        $area = DispatchAreaFactory::createOne(['state' => $state]);
        $common = [
            'state' => $state,
            'dispatchArea' => $area,
            'speciality' => SpecialityFactory::createOne(),
            'department' => DepartmentFactory::createOne(),
            'assignment' => AssignmentFactory::createOne(),
            'indicationRaw' => IndicationRawFactory::createOne(),
            'indicationNormalized' => null,
            'occasion' => null,
            'infection' => null,
            'secondaryTransport' => null,
            'assessment' => null,
        ];
        $rebuild = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);

        foreach ([
            [
                [AllocationUrgency::EMERGENCY, AllocationGender::MALE, 10, ['resus']],
                [AllocationUrgency::EMERGENCY, AllocationGender::MALE, 20, ['resus', 'cathlab']],
                [AllocationUrgency::EMERGENCY, AllocationGender::MALE, 30, []],
                [AllocationUrgency::INPATIENT, AllocationGender::FEMALE, 40, ['cathlab']],
                [AllocationUrgency::INPATIENT, AllocationGender::FEMALE, 50, []],
            ],
            [[AllocationUrgency::OUTPATIENT, AllocationGender::OTHER, 60, ['resus']]],
        ] as $allocations) {
            $hospital = HospitalFactory::createOne(['tier' => HospitalTier::FULL, 'isParticipating' => true, 'state' => $state, 'dispatchArea' => $area]);
            $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
            foreach ($allocations as [$urgency, $gender, $minutes, $indicators]) {
                $createdAt = new \DateTimeImmutable('2026-01-01 08:00:00');
                AllocationFactory::createOne([
                    ...$common,
                    'import' => $import,
                    'hospital' => $hospital,
                    'urgency' => $urgency,
                    'gender' => $gender,
                    'createdAt' => $createdAt,
                    'arrivalAt' => $createdAt->modify(sprintf('+%d minutes', $minutes)),
                    'requiresResus' => \in_array('resus', $indicators, true),
                    'requiresCathlab' => \in_array('cathlab', $indicators, true),
                ]);
            }
            $rebuild->rebuildForImport($import->getId());
        }
    }

    /**
     * @param list<AnalysisResultRow> $rows
     *
     * @return list<array{string, ?string, float|int|null, array{int, ?float, ?float, ?float, ?float, ?float}|null}>
     */
    private function summary(array $rows, AnalysisMetricKey $metric): array
    {
        return array_map(
            static fn (AnalysisResultRow $row): array => [
                $row->bucket,
                $row->seriesKey,
                $row->metricValues[$metric->value] ?? null,
                $row->boxPlot instanceof BoxPlotStats ? [
                    $row->boxPlot->count,
                    $row->boxPlot->minimum,
                    $row->boxPlot->p25,
                    $row->boxPlot->median,
                    $row->boxPlot->p75,
                    $row->boxPlot->maximum,
                ] : null,
            ],
            $rows,
        );
    }
}
