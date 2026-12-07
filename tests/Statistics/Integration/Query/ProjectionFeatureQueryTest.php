<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SecondaryTransportFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Infrastructure\Query\ProjectionFeatureQuery;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Fixture: hospital A has one allocation on 2025-04-01 with physician, CPR and resus, and one on 2024-06-15 with
 * ventilation and cath lab; hospital B has one on 2025-04-01 with every flag. The period is 2024-07-01 up to 2025-06-01.
 */
#[ResetDatabase]
final class ProjectionFeatureQueryTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    public function testClinicalFeatureCountsOnlyCountTheHospitalsAndPeriodAsked(): void
    {
        $hospitalA = $this->createFixture();

        $counts = $this->query()->clinicalFeatureCounts(new \DateTimeImmutable('2024-07-01'), new \DateTimeImmutable('2025-06-01'), [$hospitalA->getId()]);

        self::assertSame(
            ['with_physician' => 1, 'cpr' => 1, 'ventilated' => 0, 'shock' => 0, 'pregnant' => 0, 'work_accident' => 0, 'infectious' => 0],
            $counts,
        );
    }

    public function testResourceFeatureCountsOnlyCountTheHospitalsAndPeriodAsked(): void
    {
        $hospitalA = $this->createFixture();

        $counts = $this->query()->resourceFeatureCounts(new \DateTimeImmutable('2024-07-01'), new \DateTimeImmutable('2025-06-01'), [$hospitalA->getId()]);

        self::assertSame(['cathlab' => 0, 'resus' => 1], $counts);
    }

    public function testFeatureCountsWithoutLowerBoundOrHospitalFilterCountEveryRow(): void
    {
        $this->createFixture();

        $clinical = $this->query()->clinicalFeatureCounts(null, new \DateTimeImmutable('2025-06-01'), null);
        $resources = $this->query()->resourceFeatureCounts(null, new \DateTimeImmutable('2025-06-01'), null);

        self::assertSame(
            ['with_physician' => 2, 'cpr' => 2, 'ventilated' => 2, 'shock' => 1, 'pregnant' => 1, 'work_accident' => 1, 'infectious' => 1],
            $clinical,
        );
        self::assertSame(['cathlab' => 2, 'resus' => 2], $resources);
    }

    private function query(): ProjectionFeatureQuery
    {
        return self::getContainer()->get(ProjectionFeatureQuery::class);
    }

    private function createFixture(): Hospital
    {
        self::mockTime('2025-06-01 12:00:00');
        self::bootKernel();

        $state = StateFactory::createOne(['name' => 'FeatureQueryState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'FeatureQueryDispatch', 'state' => $state]);
        $hospitalA = HospitalFactory::createOne(['name' => 'FeatureQueryHospitalA', 'state' => $state, 'dispatchArea' => $dispatchArea]);
        $hospitalB = HospitalFactory::createOne(['name' => 'FeatureQueryHospitalB', 'state' => $state, 'dispatchArea' => $dispatchArea]);

        SpecialityFactory::createOne(['name' => 'FeatureQuerySpec']);
        DepartmentFactory::createOne(['name' => 'FeatureQueryDept']);
        AssignmentFactory::createOne(['name' => 'FeatureQueryAssign']);
        OccasionFactory::createOne(['name' => 'FeatureQueryOcc']);
        SecondaryTransportFactory::createOne(['name' => 'FeatureQuerySec']);
        IndicationRawFactory::createOne(['name' => 'FeatureQueryRaw', 'code' => 912_348]);
        $infection = InfectionFactory::createOne(['name' => 'FeatureQueryInf']);

        $this->allocation($hospitalA, '2025-04-01 08:00:00', ['isWithPhysician' => true, 'isCPR' => true, 'requiresResus' => true]);
        $this->allocation($hospitalA, '2024-06-15 08:00:00', ['isVentilated' => true, 'requiresCathlab' => true]);
        $this->allocation($hospitalB, '2025-04-01 09:00:00', [
            'isWithPhysician' => true,
            'isCPR' => true,
            'isVentilated' => true,
            'isShock' => true,
            'isPregnant' => true,
            'isWorkAccident' => true,
            'infection' => $infection,
            'requiresCathlab' => true,
            'requiresResus' => true,
        ]);

        return $hospitalA;
    }

    /**
     * @param array<string, mixed> $flags
     */
    private function allocation(Hospital $hospital, string $createdAt, array $flags): void
    {
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => UserFactory::createOne()]);
        $created = new \DateTimeImmutable($createdAt);

        AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'state' => $hospital->getState(),
            'dispatchArea' => $hospital->getDispatchArea(),
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'transportType' => AllocationTransportType::GROUND,
            'age' => 40,
            'requiresResus' => false,
            'requiresCathlab' => false,
            'isCPR' => false,
            'isVentilated' => false,
            'isShock' => false,
            'isPregnant' => false,
            'isWorkAccident' => false,
            'isWithPhysician' => false,
            'occasion' => null,
            'infection' => null,
            'indicationNormalized' => IndicationNormalizedFactory::createOne(),
            'createdAt' => $created,
            'arrivalAt' => $created->modify('+30 minutes'),
            ...$flags,
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());
    }
}
