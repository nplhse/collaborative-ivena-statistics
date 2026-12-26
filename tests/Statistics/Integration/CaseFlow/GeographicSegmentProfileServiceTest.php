<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\CaseFlow;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Domain\Enum\HospitalLocation;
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
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowCriteria;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowMapFeature;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowMode;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegment;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentCatalog;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentCatalogFactory;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentDistributionGroup;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentDistributionRow;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentProfileDimension;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentProfileService;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class GeographicSegmentProfileServiceTest extends KernelTestCase
{
    private int $homeId;

    private CaseFlowCriteria $criteria;

    private GeographicSegmentCatalog $catalog;

    public function testEntireAreaShowsMedianAndSharesWithoutReference(): void
    {
        $this->seedHomeAreaAllocations();

        $profile = $this->service()->build($this->criteria, $this->catalog, null, GeographicSegmentProfileDimension::Overview, CellSuppressionContext::none());

        self::assertTrue($profile->hasSelection);
        self::assertFalse($profile->suppressed);
        self::assertTrue($profile->translateLabel);
        self::assertSame(GeographicSegmentProfileService::ENTIRE_AREA_LABEL, $profile->label);
        self::assertSame(12, $profile->segmentCases);
        self::assertNull($profile->sharePercent);
        self::assertTrue($profile->showMedianTransport);
        self::assertEqualsWithDelta(15.0, (float) $profile->medianTransportMinutes, 0.01);
        self::assertFalse($profile->showsReferenceComparison());
        self::assertSame(
            ['stats.case_flow.segment.group.urgency', 'stats.case_flow.segment.group.gender'],
            array_map(static fn (GeographicSegmentDistributionGroup $group): string => $group->titleTranslationKey, $profile->groups),
        );
        // [label, count, segment %, reference %, delta pp, bar class]; 8/12 = 66.7 %, 4/12 = 33.3 %.
        self::assertSame([
            ['label.urgency.emergency', 8, 66.7, null, null, 'bg-urgency-1'],
            ['label.urgency.inpatient', 4, 33.3, null, null, 'bg-urgency-2'],
            ['label.urgency.outpatient', 0, 0.0, null, null, 'bg-urgency-3'],
        ], $this->rows($profile->groups[0]));
        self::assertSame([
            ['label.gender.male', 8, 66.7, null, null, 'bg-gender-male'],
            ['label.gender.female', 4, 33.3, null, null, 'bg-gender-female'],
            ['label.gender.other', 0, 0.0, null, null, 'bg-gender-other'],
        ], $this->rows($profile->groups[1]));
    }

    public function testOriginAreaComparesAgainstTheHospitalPopulation(): void
    {
        $this->seedHomeAreaAllocations();

        $profile = $this->service()->build(
            $this->criteria,
            $this->catalog,
            GeographicSegment::originArea($this->homeId),
            GeographicSegmentProfileDimension::Overview,
            CellSuppressionContext::none(),
        );

        self::assertFalse($profile->translateLabel);
        self::assertSame('GeoProfHome', $profile->label);
        // All 12 allocations come from the home area: share 12/12, every reference share equals the segment share.
        self::assertSame(100.0, $profile->sharePercent);
        self::assertTrue($profile->showsReferenceComparison());
        self::assertSame([
            ['label.gender.male', 8, 66.7, 66.7, 0.0, 'bg-gender-male'],
            ['label.gender.female', 4, 33.3, 33.3, 0.0, 'bg-gender-female'],
            ['label.gender.other', 0, 0.0, 0.0, 0.0, 'bg-gender-other'],
        ], $this->rows($profile->groups[1]));
    }

    public function testOriginAreaAgeDimensionCountsPerAgeGroup(): void
    {
        $this->seedHomeAreaAllocations();

        $profile = $this->service()->build(
            $this->criteria,
            $this->catalog,
            GeographicSegment::originArea($this->homeId),
            GeographicSegmentProfileDimension::Age,
            CellSuppressionContext::none(),
        );

        self::assertCount(1, $profile->groups);
        self::assertSame([
            ['stats.benchmark.age_group.0_17', 4, 33.3, 33.3, 0.0, ''],
            ['stats.benchmark.age_group.18_29', 0, 0.0, 0.0, 0.0, ''],
            ['stats.benchmark.age_group.30_39', 0, 0.0, 0.0, 0.0, ''],
            ['stats.benchmark.age_group.40_49', 8, 66.7, 66.7, 0.0, ''],
            ['stats.benchmark.age_group.50_59', 0, 0.0, 0.0, 0.0, ''],
            ['stats.benchmark.age_group.60_69', 0, 0.0, 0.0, 0.0, ''],
            ['stats.benchmark.age_group.70_79', 0, 0.0, 0.0, 0.0, ''],
            ['stats.benchmark.age_group.80_89', 0, 0.0, 0.0, 0.0, ''],
            ['stats.benchmark.age_group.90_99', 0, 0.0, 0.0, 0.0, ''],
        ], $this->rows($profile->groups[0]));
    }

    public function testUnknownOriginAreaIsSuppressedWithoutLabel(): void
    {
        $this->seedHomeAreaAllocations();

        $profile = $this->service()->build(
            $this->criteria,
            $this->catalog,
            GeographicSegment::originArea(9_999_999),
            GeographicSegmentProfileDimension::Overview,
            CellSuppressionContext::none(),
        );

        self::assertFalse($profile->translateLabel);
        self::assertNull($profile->label);
        self::assertTrue($profile->suppressed);
        self::assertSame(0, $profile->segmentCases);
        self::assertSame([], $profile->groups);
    }

    public function testTravelBandHidesMedianAndCountsResources(): void
    {
        $this->seedHomeAreaAllocations();

        $profile = $this->service()->build(
            $this->criteria,
            $this->catalog,
            GeographicSegment::travelTimeBand('10_20'),
            GeographicSegmentProfileDimension::Resources,
            CellSuppressionContext::none(),
        );

        self::assertSame('statistics.distribution.transport_time_bucket.10_20', $profile->label);
        self::assertTrue($profile->translateLabel);
        self::assertFalse($profile->showMedianTransport);
        self::assertNull($profile->medianTransportMinutes);
        self::assertTrue($profile->showsReferenceComparison());
        // All 12 allocations took 15 minutes, so the band holds the whole population.
        self::assertSame([
            ['statistics.distribution.dim.requires_resus', 8, 66.7, 66.7, 0.0, ''],
            ['statistics.distribution.dim.requires_cathlab', 0, 0.0, 0.0, 0.0, ''],
        ], $this->rows($profile->groups[0]));
    }

    public function testTravelBandCountsClinicalFeatures(): void
    {
        $this->seedHomeAreaAllocations();

        $profile = $this->service()->build(
            $this->criteria,
            $this->catalog,
            GeographicSegment::travelTimeBand('10_20'),
            GeographicSegmentProfileDimension::Features,
            CellSuppressionContext::none(),
        );

        self::assertSame([
            ['statistics.distribution.dim.is_with_physician', 8, 66.7, 66.7, 0.0, ''],
            ['statistics.distribution.dim.is_cpr', 0, 0.0, 0.0, 0.0, ''],
            ['statistics.distribution.dim.is_ventilated', 4, 33.3, 33.3, 0.0, ''],
            ['stats.analysis.feature.is_shock', 12, 100.0, 100.0, 0.0, ''],
            ['stats.analysis.feature.is_pregnant', 4, 33.3, 33.3, 0.0, ''],
            ['stats.analysis.feature.is_work_accident', 8, 66.7, 66.7, 0.0, ''],
            ['field.infection', 0, 0.0, 0.0, 0.0, ''],
        ], $this->rows($profile->groups[0]));
    }

    /**
     * #1795: 10 cases, 1 without age; 3 of the 9 with an age are 80–89 → 33.3 %, not 30 %.
     */
    public function testAgeSharesLeaveOutCasesWithoutAge(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'geo-age-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'GeoAgeState']);
        $home = DispatchAreaFactory::createOne(['name' => 'GeoAgeHome', 'state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'GeoAgeHospital', 'state' => $state, 'dispatchArea' => $home]);
        SpecialityFactory::createOne(['name' => 'GeoAgeSpec']);
        DepartmentFactory::createOne(['name' => 'GeoAgeDept']);
        AssignmentFactory::createOne(['name' => 'GeoAgeAssign']);
        IndicationRawFactory::createOne(['name' => 'GeoAgeRaw', 'code' => 912_712]);
        $import = ImportFactory::createOne(['name' => 'GeoAgeImport', 'hospital' => $hospital, 'createdBy' => $user]);
        $defaults = [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $home,
            'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:15:00'),
        ];
        AllocationFactory::createMany(6, ['age' => 55] + $defaults);
        AllocationFactory::createMany(3, ['age' => 85] + $defaults);
        $withoutAge = AllocationFactory::createOne(['age' => 30] + $defaults);
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());
        // The import rejects rows without an age today; the projection column is nullable, so set it directly.
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE allocation_stats_projection SET age = NULL WHERE id = :id', ['id' => $withoutAge->getId()]);

        $criteria = new CaseFlowCriteria(
            new StatisticsFilter(StatisticsFilterScope::Hospital, $hospital->getId(), null, StatisticsFilterPeriod::Last12Months),
            new StatisticsScopeCriteria([$hospital->getId()]),
            new StatisticsPeriodBounds(null),
            CaseFlowMode::HospitalOrigin,
        );
        $catalog = new GeographicSegmentCatalogFactory()->fromMapFeatures(
            [new CaseFlowMapFeature($home->getId(), 'GeoAgeHome', 'geoagehome', 10, 100.0, false)],
            null,
            true,
        );

        $rows = self::getContainer()->get(GeographicSegmentProfileService::class)->build(
            $criteria,
            $catalog,
            GeographicSegment::originArea($home->getId()),
            GeographicSegmentProfileDimension::Age,
            CellSuppressionContext::none(),
        )->groups[0]->rows;

        self::assertSame(
            [['stats.benchmark.age_group.50_59', 6, 66.7], ['stats.benchmark.age_group.80_89', 3, 33.3]],
            [[$rows[4]->labelTranslationKey, $rows[4]->count, $rows[4]->segmentPercent], [$rows[7]->labelTranslationKey, $rows[7]->count, $rows[7]->segmentPercent]],
        );
    }

    public function testTravelBandUrgencyIsComparedAgainstHospitalPopulation(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'geo-prof-cmp-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'GeoProfCmpState']);
        $home = DispatchAreaFactory::createOne(['name' => 'GeoProfCmpHome', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'GeoProfCmpHospital',
            'state' => $state,
            'dispatchArea' => $home,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'GeoProfCmpSpec']);
        DepartmentFactory::createOne(['name' => 'GeoProfCmpDept']);
        AssignmentFactory::createOne(['name' => 'GeoProfCmpAssign']);
        IndicationRawFactory::createOne(['name' => 'GeoProfCmpRaw', 'code' => 912_712]);

        $import = ImportFactory::createOne(['name' => 'GeoProfCmpImport', 'hospital' => $hospital, 'createdBy' => $user]);
        AllocationFactory::createMany(10, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $home,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'age' => 40,
            'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:15:00'),
        ]);
        AllocationFactory::createMany(10, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $home,
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'age' => 12,
            'createdAt' => new \DateTimeImmutable('2026-04-02 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-02 09:25:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $criteria = new CaseFlowCriteria(
            new StatisticsFilter(StatisticsFilterScope::Hospital, $hospital->getId(), null, StatisticsFilterPeriod::Last12Months),
            new StatisticsScopeCriteria([$hospital->getId()]),
            new StatisticsPeriodBounds(null),
            CaseFlowMode::HospitalOrigin,
        );
        $catalog = new GeographicSegmentCatalogFactory()->fromMapFeatures(
            [new CaseFlowMapFeature($home->getId(), 'GeoProfCmpHome', 'geoprofcmphome', 20, 100.0, false)],
            null,
            true,
        );
        $profile = self::getContainer()->get(GeographicSegmentProfileService::class)->build(
            $criteria,
            $catalog,
            GeographicSegment::travelTimeBand('10_20'),
            GeographicSegmentProfileDimension::Overview,
            CellSuppressionContext::none(),
        );

        self::assertSame(10, $profile->segmentCases);
        self::assertSame(20, $profile->populationCases);
        self::assertTrue($profile->showsReferenceComparison());
        self::assertCount(2, $profile->groups);
        $rows = $profile->groups[0]->rows;
        self::assertSame('label.urgency.emergency', $rows[0]->labelTranslationKey);
        self::assertSame(10, $rows[0]->count);
        self::assertSame(100.0, $rows[0]->segmentPercent);
        self::assertSame(50.0, $rows[0]->referencePercent);
        self::assertSame(50.0, $rows[0]->deltaPp);
        self::assertSame('label.urgency.inpatient', $rows[1]->labelTranslationKey);
        self::assertSame(0, $rows[1]->count);
        self::assertSame(0.0, $rows[1]->segmentPercent);
        self::assertSame(50.0, $rows[1]->referencePercent);
        self::assertSame(-50.0, $rows[1]->deltaPp);
        self::assertSame('label.urgency.outpatient', $rows[2]->labelTranslationKey);
        self::assertSame(0, $rows[2]->count);
        self::assertSame(0.0, $rows[2]->segmentPercent);
        self::assertSame(0.0, $rows[2]->referencePercent);
        self::assertSame(0.0, $rows[2]->deltaPp);
    }

    /**
     * Home area, 2026-04, all 15 minutes transport:
     *  - 8 allocations: male, emergency, age 40, resus, with physician, shock, work accident;
     *  - 4 allocations: female, inpatient, age 17, ventilated, shock, pregnant.
     * Every other clinical flag is false and no allocation has an infection.
     */
    private function seedHomeAreaAllocations(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'geo-prof-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'GeoProfState']);
        $home = DispatchAreaFactory::createOne(['name' => 'GeoProfHome', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'GeoProfHospital',
            'state' => $state,
            'dispatchArea' => $home,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);
        $import = ImportFactory::createOne(['name' => 'GeoProfImport', 'hospital' => $hospital, 'createdBy' => $user]);

        $common = [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $home,
            'speciality' => SpecialityFactory::createOne(['name' => 'GeoProfSpec']),
            'department' => DepartmentFactory::createOne(['name' => 'GeoProfDept']),
            'assignment' => AssignmentFactory::createOne(['name' => 'GeoProfAssign']),
            'indicationRaw' => IndicationRawFactory::createOne(['name' => 'GeoProfRaw', 'code' => 912_711]),
            'indicationNormalized' => null,
            'occasion' => null,
            'secondaryTransport' => null,
            'assessment' => null,
            'infection' => null,
            'requiresCathlab' => false,
            'isCPR' => false,
            'isShock' => true,
        ];
        AllocationFactory::createMany(8, [
            ...$common,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'age' => 40,
            'requiresResus' => true,
            'isWithPhysician' => true,
            'isVentilated' => false,
            'isPregnant' => false,
            'isWorkAccident' => true,
            'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:15:00'),
        ]);
        AllocationFactory::createMany(4, [
            ...$common,
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'age' => 17,
            'isPregnant' => true,
            'isWorkAccident' => false,
            'requiresResus' => false,
            'isWithPhysician' => false,
            'isVentilated' => true,
            'createdAt' => new \DateTimeImmutable('2026-04-02 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-02 09:15:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $this->homeId = $home->getId();
        $this->criteria = new CaseFlowCriteria(
            new StatisticsFilter(StatisticsFilterScope::Hospital, $hospital->getId(), null, StatisticsFilterPeriod::Last12Months),
            new StatisticsScopeCriteria([$hospital->getId()]),
            new StatisticsPeriodBounds(null),
            CaseFlowMode::HospitalOrigin,
        );
        $this->catalog = new GeographicSegmentCatalogFactory()->fromMapFeatures(
            [new CaseFlowMapFeature($home->getId(), 'GeoProfHome', 'geoprofhome', 12, 100.0, false)],
            null,
            true,
        );
    }

    /**
     * @return list<array{string, int, float, ?float, ?float, string}>
     */
    private function rows(GeographicSegmentDistributionGroup $group): array
    {
        return array_map(
            static fn (GeographicSegmentDistributionRow $row): array => [
                $row->labelTranslationKey,
                $row->count,
                $row->segmentPercent,
                $row->referencePercent,
                $row->deltaPp,
                $row->barClass,
            ],
            $group->rows,
        );
    }

    private function service(): GeographicSegmentProfileService
    {
        return self::getContainer()->get(GeographicSegmentProfileService::class);
    }
}
