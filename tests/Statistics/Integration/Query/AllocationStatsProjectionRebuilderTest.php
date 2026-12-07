<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationTransportType;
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
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SecondaryTransportFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\Mapping\AllocationStatsDayTimeBucketProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsHospitalLocationProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsHospitalTierProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsShiftBucketProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsTransportTypeProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsUrgencyProjectionCode;
use App\Statistics\Infrastructure\Entity\AllocationStatsProjection;
use App\Statistics\Infrastructure\Repository\AllocationStatsProjectionRepository;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class AllocationStatsProjectionRebuilderTest extends KernelTestCase
{
    use Factories;

    public function testRebuildForImportWritesExpectedProjectionRow(): void
    {
        self::bootKernel();

        $user = UserFactory::createOne(['username' => 'stats-proj-'.bin2hex(random_bytes(5))]);
        $state = StateFactory::createOne(['name' => 'StatsProjState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'StatsProjDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'StatsProjHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);
        $import = ImportFactory::createOne([
            'name' => 'StatsProjImport',
            'hospital' => $hospital,
            'createdBy' => $user,
        ]);

        SpecialityFactory::createOne(['name' => 'StatsProjSpeciality']);
        DepartmentFactory::createOne(['name' => 'StatsProjDepartment']);
        AssignmentFactory::createOne(['name' => 'StatsProjAssignment']);
        OccasionFactory::createOne(['name' => 'StatsProjOccasion']);
        $secondaryTransport = SecondaryTransportFactory::createOne(['name' => 'StatsProjSecondary']);
        InfectionFactory::createOne(['name' => 'StatsProjInfection']);
        IndicationRawFactory::createOne(['name' => 'StatsProjIndRaw', 'code' => 912_345]);
        $indicationNormalized = IndicationNormalizedFactory::createOne(['name' => 'StatsProjIndNorm']);
        $secondaryIndicationRaw = IndicationRawFactory::createOne(['name' => 'StatsProjSecIndRaw', 'code' => 888]);
        $secondaryIndicationNormalized = IndicationNormalizedFactory::createOne(['name' => 'StatsProjSecIndNorm']);

        $createdAt = new \DateTimeImmutable('2025-06-15 10:00:00');
        $arrivalAt = new \DateTimeImmutable('2025-06-15 11:30:00');

        $allocation = AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'createdAt' => $createdAt,
            'arrivalAt' => $arrivalAt,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'transportType' => AllocationTransportType::GROUND,
            'age' => 42,
            'requiresResus' => true,
            'requiresCathlab' => false,
            'isCPR' => false,
            'isVentilated' => true,
            'isWorkAccident' => true,
            'isWithPhysician' => false,
            'occasion' => null,
            'infection' => null,
            'indicationNormalized' => $indicationNormalized,
            'secondaryIndicationRaw' => $secondaryIndicationRaw,
            'secondaryIndicationNormalized' => $secondaryIndicationNormalized,
            'secondaryTransport' => $secondaryTransport,
            'departmentWasClosed' => true,
        ]);

        $importId = $import->getId();
        $allocationId = $allocation->getId();

        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);
        $rebuilder->rebuildForImport($importId);

        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $row = $connection->fetchAssociative(
            'SELECT * FROM allocation_stats_projection WHERE id = :id',
            ['id' => $allocationId]
        );

        self::assertIsArray($row, 'Projection row should exist for allocation id '.$allocationId);

        self::assertSame($allocationId, (int) $row['id']);
        self::assertSame($importId, (int) $row['import_id']);
        self::assertSame($hospital->getId(), (int) $row['hospital_id']);
        self::assertSame($state->getId(), (int) $row['state_id']);
        self::assertSame($dispatchArea->getId(), (int) $row['dispatch_area_id']);

        self::assertNull($row['occasion_id'] ?? null);
        self::assertNull($row['infection_id'] ?? null);
        self::assertSame($indicationNormalized->getId(), (int) $row['indication_normalized_id']);
        self::assertSame($secondaryIndicationNormalized->getId(), (int) $row['secondary_indication_normalized_id']);

        self::assertSame(90, (int) $row['transport_time_minutes']);
        self::assertSame(2025, (int) $row['created_year']);
        self::assertSame(2, (int) $row['created_quarter']);
        self::assertSame(6, (int) $row['created_month']);
        self::assertSame((int) $createdAt->format('W'), (int) $row['created_week']);
        self::assertSame(15, (int) $row['created_day']);
        self::assertSame((int) $createdAt->format('N'), (int) $row['created_weekday']);
        self::assertSame(10, (int) $row['created_hour']);
        self::assertSame(
            AllocationStatsDayTimeBucketProjectionCode::Morning->value,
            (int) $row['day_time_bucket_code'],
        );
        self::assertSame(
            AllocationStatsShiftBucketProjectionCode::EarlyShift->value,
            (int) $row['shift_bucket_code'],
        );

        self::assertSame(42, (int) $row['age']);
        self::assertSame(AllocationStatsGenderProjectionCode::Male->value, (int) $row['gender_code']);
        self::assertSame(AllocationStatsUrgencyProjectionCode::Emergency->value, (int) $row['urgency_code']);
        self::assertSame(AllocationStatsTransportTypeProjectionCode::Ground->value, (int) $row['transport_type_code']);
        self::assertSame(AllocationStatsHospitalTierProjectionCode::Full->value, (int) $row['hospital_tier_code']);
        self::assertSame(AllocationStatsHospitalLocationProjectionCode::Urban->value, (int) $row['hospital_location_code']);

        self::assertTrue($this->toBool($row['requires_resus']));
        self::assertFalse($this->toBool($row['requires_cathlab']));
        self::assertFalse($this->toBool($row['is_cpr']));
        self::assertTrue($this->toBool($row['is_ventilated']));
        self::assertTrue($this->toBool($row['is_work_accident']));
        self::assertFalse($this->toBool($row['is_with_physician']));
        self::assertSame($secondaryTransport->getId(), (int) $row['secondary_transport_id']);
        self::assertTrue($this->toBool($row['department_was_closed']));

        $repo = self::getContainer()->get(AllocationStatsProjectionRepository::class);
        $projection = $repo->find($allocationId);
        self::assertInstanceOf(AllocationStatsProjection::class, $projection);

        self::assertSame($allocationId, $projection->getId());
        self::assertSame($importId, $projection->getImportId());
        self::assertSame($hospital->getId(), $projection->getHospitalId());
        self::assertSame($state->getId(), $projection->getStateId());
        self::assertSame($dispatchArea->getId(), $projection->getDispatchAreaId());
        self::assertSame($allocation->getSpeciality()->getId(), $projection->getSpecialityId());
        self::assertSame($allocation->getDepartment()->getId(), $projection->getDepartmentId());
        self::assertNull($projection->getOccasionId());
        self::assertSame($allocation->getAssignment()->getId(), $projection->getAssignmentId());
        self::assertNull($projection->getInfectionId());
        self::assertSame($indicationNormalized->getId(), $projection->getIndicationNormalizedId());
        self::assertSame($secondaryIndicationNormalized->getId(), $projection->getSecondaryIndicationNormalizedId());

        self::assertEquals($createdAt, $projection->getCreatedAt());
        self::assertEquals($arrivalAt, $projection->getArrivalAt());
        self::assertSame(2025, $projection->getCreatedYear());
        self::assertSame(2, $projection->getCreatedQuarter());
        self::assertSame(6, $projection->getCreatedMonth());
        self::assertSame((int) $createdAt->format('W'), $projection->getCreatedWeek());
        self::assertSame(15, $projection->getCreatedDay());
        self::assertSame((int) $createdAt->format('N'), $projection->getCreatedWeekday());
        self::assertSame(10, $projection->getCreatedHour());
        self::assertSame(AllocationStatsDayTimeBucketProjectionCode::Morning->value, $projection->getDayTimeBucketCode());
        self::assertSame(AllocationStatsShiftBucketProjectionCode::EarlyShift->value, $projection->getShiftBucketCode());
        self::assertSame(90, $projection->getTransportTimeMinutes());

        self::assertSame(42, $projection->getAge());
        self::assertSame(AllocationStatsGenderProjectionCode::Male->value, $projection->getGenderCode());
        self::assertSame(AllocationStatsUrgencyProjectionCode::Emergency->value, $projection->getUrgencyCode());
        self::assertSame(AllocationStatsTransportTypeProjectionCode::Ground->value, $projection->getTransportTypeCode());
        self::assertSame(AllocationStatsHospitalTierProjectionCode::Full->value, $projection->getHospitalTierCode());
        self::assertSame(AllocationStatsHospitalLocationProjectionCode::Urban->value, $projection->getHospitalLocationCode());

        self::assertTrue($projection->isRequiresResus());
        self::assertFalse($projection->isRequiresCathlab());
        self::assertFalse($projection->isCpr());
        self::assertTrue($projection->isVentilated());
        self::assertTrue($projection->isWorkAccident());
        self::assertFalse($projection->isWithPhysician());
        self::assertSame($secondaryTransport->getId(), $projection->getSecondaryTransportId());
        self::assertTrue($projection->isDepartmentWasClosed());
    }

    public function testRebuildTwiceKeepsStableRowCountPerImport(): void
    {
        self::bootKernel();

        $d = $this->seedReferenceGraph();

        $base = [
            'import' => $d['import'],
            'hospital' => $d['hospital'],
            'state' => $d['state'],
            'dispatchArea' => $d['dispatchArea'],
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'transportType' => AllocationTransportType::AIR,
            'age' => 55,
            'requiresResus' => false,
            'requiresCathlab' => true,
            'isCPR' => false,
            'isVentilated' => false,
            'isWorkAccident' => false,
            'isWithPhysician' => true,
            'occasion' => null,
            'infection' => null,
            'indicationNormalized' => $d['indicationNormalized'],
            'createdAt' => new \DateTimeImmutable('2025-03-01 08:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2025-03-01 08:45:00'),
        ];

        AllocationFactory::createOne($base);
        AllocationFactory::createOne(array_merge($base, [
            'createdAt' => new \DateTimeImmutable('2025-03-02 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2025-03-02 10:00:00'),
            'age' => 60,
        ]));

        $importId = $d['import']->getId();
        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);

        $rebuilder->rebuildForImport($importId);
        $rebuilder->rebuildForImport($importId);

        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $count = (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM allocation_stats_projection WHERE import_id = :i',
            ['i' => $importId]
        );

        self::assertSame(2, $count);
    }

    /**
     * #1787: a negative duration is a missing transport time, also when it rounds to 0 minutes.
     */
    public function testTransportTimeIsNullForNegativeDurations(): void
    {
        self::bootKernel();

        $graph = $this->seedReferenceGraph();
        $durations = ['zero' => '+0 seconds', 'minus_20_seconds' => '-20 seconds', 'minus_10_minutes' => '-10 minutes', 'plus_15_minutes' => '+15 minutes'];
        $ids = [];
        foreach ($durations as $key => $offset) {
            $createdAt = new \DateTimeImmutable('2025-03-01 08:00:00');
            $ids[$key] = AllocationFactory::createOne(array_merge($this->allocationDefaults($graph), [
                'createdAt' => $createdAt,
                'arrivalAt' => $createdAt->modify($offset),
            ]))->getId();
        }

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($graph['import']->getId());

        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $minutes = [];
        foreach ($ids as $key => $id) {
            $value = $connection->fetchOne('SELECT transport_time_minutes FROM allocation_stats_projection WHERE id = :id', ['id' => $id]);
            $minutes[$key] = null === $value ? null : (int) $value;
        }

        self::assertSame(['zero' => 0, 'minus_20_seconds' => null, 'minus_10_minutes' => null, 'plus_15_minutes' => 15], $minutes);
    }

    public function testDeleteForImportRemovesOnlyMatchingRowsAndIsIdempotent(): void
    {
        self::bootKernel();

        $importA = $this->seedReferenceGraph('del-a');
        $importB = $this->seedReferenceGraph('del-b');

        $baseA = $this->allocationDefaults($importA);
        AllocationFactory::createOne($baseA);
        AllocationFactory::createOne(array_merge($baseA, [
            'createdAt' => new \DateTimeImmutable('2025-03-02 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2025-03-02 10:00:00'),
            'age' => 61,
        ]));

        $baseB = $this->allocationDefaults($importB);
        AllocationFactory::createOne($baseB);

        $importAId = $importA['import']->getId();
        $importBId = $importB['import']->getId();
        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);

        $rebuilder->rebuildForImport($importAId);
        $rebuilder->rebuildForImport($importBId);

        self::assertSame(2, $this->countProjectionRows($importAId));
        self::assertSame(1, $this->countProjectionRows($importBId));

        $deleted = $rebuilder->deleteForImport($importAId);
        self::assertSame(2, $deleted);
        self::assertSame(0, $this->countProjectionRows($importAId));
        self::assertSame(1, $this->countProjectionRows($importBId));

        self::assertSame(0, $rebuilder->deleteForImport($importAId));
        self::assertSame(1, $this->countProjectionRows($importBId));
    }

    public function testTruncateRemovesTheRowsOfEveryImport(): void
    {
        self::bootKernel();
        $importA = $this->seedReferenceGraph('trunc-a');
        $importB = $this->seedReferenceGraph('trunc-b');
        AllocationFactory::createOne($this->allocationDefaults($importA));
        AllocationFactory::createOne($this->allocationDefaults($importB));
        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);
        $rebuilder->rebuildForImport($importA['import']->getId());
        $rebuilder->rebuildForImport($importB['import']->getId());

        $rebuilder->truncate();

        self::assertSame(0, $this->countProjectionRows($importA['import']->getId()));
        self::assertSame(0, $this->countProjectionRows($importB['import']->getId()));
    }

    public function testRebuildForEmptyImportClearsStaleProjectionRows(): void
    {
        self::bootKernel();

        $d = $this->seedReferenceGraph('empty');
        $importId = $d['import']->getId();
        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);

        $allocation = AllocationFactory::createOne($this->allocationDefaults($d));
        $rebuilder->rebuildForImport($importId);
        self::assertSame(1, $this->countProjectionRows($importId));

        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $connection->executeStatement(
            'DELETE FROM allocation WHERE id = :id',
            ['id' => $allocation->getId()],
        );

        $rebuilder->rebuildForImport($importId);

        self::assertSame(0, $this->countProjectionRows($importId));
        self::assertSame(
            0,
            (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM allocation WHERE import_id = :i',
                ['i' => $importId],
            ),
        );
    }

    public function testRebuildAfterAllocationDeletionDropsOrphanProjectionRows(): void
    {
        self::bootKernel();

        $d = $this->seedReferenceGraph('orphan');
        $base = $this->allocationDefaults($d);

        $kept = AllocationFactory::createOne($base);
        $removed = AllocationFactory::createOne(array_merge($base, [
            'createdAt' => new \DateTimeImmutable('2025-03-02 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2025-03-02 10:00:00'),
            'age' => 62,
        ]));

        $importId = $d['import']->getId();
        $keptId = $kept->getId();
        $removedId = $removed->getId();
        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);

        $rebuilder->rebuildForImport($importId);
        self::assertSame(2, $this->countProjectionRows($importId));

        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $connection->executeStatement(
            'DELETE FROM allocation WHERE id = :id',
            ['id' => $removedId],
        );

        $rebuilder->rebuildForImport($importId);

        self::assertSame(1, $this->countProjectionRows($importId));
        self::assertSame(
            $keptId,
            (int) $connection->fetchOne(
                'SELECT id FROM allocation_stats_projection WHERE import_id = :i',
                ['i' => $importId],
            ),
        );
        self::assertSame(
            0,
            (int) $connection->fetchOne(
                'SELECT COUNT(*) FROM allocation_stats_projection WHERE id = :id',
                ['id' => $removedId],
            ),
        );
    }

    /**
     * @return array{
     *     user: object,
     *     state: object,
     *     dispatchArea: object,
     *     hospital: object,
     *     import: object,
     *     indicationNormalized: object
     * }
     */
    private function seedReferenceGraph(string $suffix = 'seed'): array
    {
        $token = $suffix.'-'.bin2hex(random_bytes(3));
        $user = UserFactory::createOne(['username' => 'stats-proj-'.$token]);
        $state = StateFactory::createOne(['name' => 'StatsProjState-'.$token]);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'StatsProjDispatch-'.$token, 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'StatsProjHospital-'.$token,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
        ]);
        $import = ImportFactory::createOne([
            'name' => 'StatsProjImport-'.$token,
            'hospital' => $hospital,
            'createdBy' => $user,
        ]);

        SpecialityFactory::createOne(['name' => 'StatsProjSpec-'.$token]);
        DepartmentFactory::createOne(['name' => 'StatsProjDept-'.$token]);
        AssignmentFactory::createOne(['name' => 'StatsProjAssign-'.$token]);
        OccasionFactory::createOne(['name' => 'StatsProjOcc-'.$token]);
        SecondaryTransportFactory::createOne(['name' => 'StatsProjSec-'.$token]);
        InfectionFactory::createOne(['name' => 'StatsProjInf-'.$token]);
        IndicationRawFactory::createOne(['name' => 'StatsProjRaw-'.$token, 'code' => random_int(100_000, 999_999)]);
        $indicationNormalized = IndicationNormalizedFactory::createOne(['name' => 'StatsProjNorm-'.$token]);

        return [
            'user' => $user,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'hospital' => $hospital,
            'import' => $import,
            'indicationNormalized' => $indicationNormalized,
        ];
    }

    /**
     * @param array{
     *     user: object,
     *     state: object,
     *     dispatchArea: object,
     *     hospital: object,
     *     import: object,
     *     indicationNormalized: object
     * } $graph
     *
     * @return array<string, mixed>
     */
    private function allocationDefaults(array $graph): array
    {
        return [
            'import' => $graph['import'],
            'hospital' => $graph['hospital'],
            'state' => $graph['state'],
            'dispatchArea' => $graph['dispatchArea'],
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'transportType' => AllocationTransportType::AIR,
            'age' => 55,
            'requiresResus' => false,
            'requiresCathlab' => true,
            'isCPR' => false,
            'isVentilated' => false,
            'isWorkAccident' => false,
            'isWithPhysician' => true,
            'occasion' => null,
            'infection' => null,
            'indicationNormalized' => $graph['indicationNormalized'],
            'createdAt' => new \DateTimeImmutable('2025-03-01 08:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2025-03-01 08:45:00'),
        ];
    }

    private function countProjectionRows(int $importId): int
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');

        return (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM allocation_stats_projection WHERE import_id = :i',
            ['i' => $importId],
        );
    }

    private function toBool(mixed $value): bool
    {
        if (\is_bool($value)) {
            return $value;
        }

        if (\is_int($value) || \is_float($value)) {
            return 0 !== (int) $value;
        }

        $v = strtolower(trim((string) $value));

        return match ($v) {
            '1', 't', 'true', 'yes' => true,
            default => false,
        };
    }
}
