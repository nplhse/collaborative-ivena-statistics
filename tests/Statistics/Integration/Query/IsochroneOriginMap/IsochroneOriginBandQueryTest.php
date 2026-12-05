<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\IsochroneOriginMap;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Insights\InsightPopulationFilter;
use App\Statistics\Application\IsochroneOriginMap\IsochroneOriginBandQueryInterface;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class IsochroneOriginBandQueryTest extends KernelTestCase
{
    use Factories;
    use InsertsProjectionRowsTrait;

    public function testGroupsByTenMinuteBandsAndRespectsIndicationFilter(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'iso-band-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'IsoBandState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'IsoBandDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'IsoBandHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'IsoBandSpec']);
        $targetSpeciality = SpecialityFactory::createOne(['name' => 'IsoBand Target Spec']);
        $otherSpeciality = SpecialityFactory::createOne(['name' => 'IsoBand Other Spec']);
        DepartmentFactory::createOne(['name' => 'IsoBandDept']);
        AssignmentFactory::createOne(['name' => 'IsoBandAssign']);
        IndicationRawFactory::createOne(['name' => 'IsoBandRaw', 'code' => 912_360]);
        $targetIndication = IndicationNormalizedFactory::createOne(['name' => 'IsoBand Target']);
        $otherIndication = IndicationNormalizedFactory::createOne(['name' => 'IsoBand Other']);

        $import = ImportFactory::createOne(['name' => 'IsoBandImport', 'hospital' => $hospital, 'createdBy' => $user]);

        $base = [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'age' => 40,
        ];

        $created = new \DateTimeImmutable('2026-04-01 08:00:00');
        AllocationFactory::createOne($base + [
            'indicationNormalized' => $targetIndication,
            'speciality' => $targetSpeciality,
            'createdAt' => $created,
            'arrivalAt' => $created->modify('+4 minutes'),
        ]);
        AllocationFactory::createOne($base + [
            'indicationNormalized' => $targetIndication,
            'speciality' => $targetSpeciality,
            'createdAt' => $created,
            'arrivalAt' => $created->modify('+15 minutes'),
        ]);
        AllocationFactory::createOne($base + [
            'indicationNormalized' => $targetIndication,
            'speciality' => $targetSpeciality,
            'createdAt' => $created,
            'arrivalAt' => $created,
        ]);
        AllocationFactory::createOne($base + [
            'indicationNormalized' => $targetIndication,
            'speciality' => $targetSpeciality,
            'createdAt' => $created,
            'arrivalAt' => $created->modify('+55 minutes'),
        ]);
        AllocationFactory::createOne($base + [
            'indicationNormalized' => $otherIndication,
            'speciality' => $otherSpeciality,
            'createdAt' => $created,
            'arrivalAt' => $created->modify('+8 minutes'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $query = self::getContainer()->get(IsochroneOriginBandQueryInterface::class);
        $scope = new StatisticsScopeCriteria([$hospital->getId()]);
        $from = new \DateTimeImmutable('2026-04-01 00:00:00');
        $toExclusive = new \DateTimeImmutable('2026-05-01 00:00:00');

        $all = $query->fetch($from, $toExclusive, $scope);
        self::assertSame(3, $all->countFor('10'));
        self::assertSame(1, $all->countFor('20'));
        self::assertSame(0, $all->countFor('unknown'));
        self::assertSame(1, $all->countFor('beyond_max'));
        self::assertSame(5, $all->total());

        $filtered = $query->fetch($from, $toExclusive, $scope, [$targetIndication->getId()]);
        self::assertSame(2, $filtered->countFor('10'));
        self::assertSame(1, $filtered->countFor('20'));
        self::assertSame(0, $filtered->countFor('unknown'));
        self::assertSame(1, $filtered->countFor('beyond_max'));
        self::assertSame(4, $filtered->total());

        $empty = $query->fetch($from, $toExclusive, $scope, []);
        self::assertSame(0, $empty->total());

        $bySpeciality = $query->fetch(
            $from,
            $toExclusive,
            $scope,
            null,
            null,
            null,
            InsightPopulationFilter::of('speciality_id', [$targetSpeciality->getId()]),
        );
        self::assertSame(4, $bySpeciality->total());
        self::assertSame(2, $bySpeciality->countFor('10'));
        self::assertSame(1, $bySpeciality->countFor('20'));
        self::assertSame(1, $bySpeciality->countFor('beyond_max'));

        $noHospitals = $query->fetch($from, $toExclusive, new StatisticsScopeCriteria([]));
        self::assertSame(0, $noHospitals->total());
    }

    /**
     * Hospital 101 in April 2026: 5 minutes urgency 1 closed department, 15 minutes urgency 1 regular, 25 minutes
     * urgency 2 closed department, 35 minutes urgency 2 with an unknown flag (counts as regular).
     */
    public function testTheClosedDepartmentFlagAndTheDrawerFilterNarrowTheBands(): void
    {
        self::bootKernel();
        foreach ([[5, 1, true], [15, 1, false], [25, 2, true], [35, 2, null]] as $day => [$minutes, $urgency, $closed]) {
            $this->insertProjectionRow(\sprintf('2026-04-%02d 08:00:00', $day + 2), [
                'hospital_id' => 101,
                'transport_time_minutes' => $minutes,
                'urgency_code' => $urgency,
                'department_was_closed' => $closed,
            ]);
        }
        $query = self::getContainer()->get(IsochroneOriginBandQueryInterface::class);
        $bands = static fn (?bool $departmentWasClosed, ?StatisticsDrawerFilter $drawer = null): array => $query->fetch(
            new \DateTimeImmutable('2026-04-01 00:00:00'),
            new \DateTimeImmutable('2026-05-01 00:00:00'),
            new StatisticsScopeCriteria([101]),
            null,
            $departmentWasClosed,
            $drawer,
        )->countsByKey;

        self::assertSame(['10' => 1, '30' => 1], $this->sorted($bands(true)));
        self::assertSame(['20' => 1, '40' => 1], $this->sorted($bands(false)));
        self::assertSame(['10' => 1, '20' => 1], $this->sorted($bands(null, new StatisticsDrawerFilter(urgency: 1))));
        // An active drawer filter replaces the separate flag; the controller reads both from the same URL key, so the
        // drawer carries the flag itself.
        self::assertSame(['10' => 1, '20' => 1], $this->sorted($bands(true, new StatisticsDrawerFilter(urgency: 1))));
        self::assertSame(['10' => 1], $this->sorted($bands(false, new StatisticsDrawerFilter(urgency: 1, departmentWasClosed: true))));
    }

    /**
     * @param array<string, int> $counts
     *
     * @return array<string, int>
     */
    private function sorted(array $counts): array
    {
        ksort($counts);

        return $counts;
    }
}
