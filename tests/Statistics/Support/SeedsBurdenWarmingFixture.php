<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\DBAL\Connection;

/**
 * Hospital "Warm North" (owner and a grantee with the Statistics permission) and hospital "Warm South" (another
 * owner), one closure each on 1 May 2026; "now" is 15 June 2026, so the default period (last 12 months) covers both.
 */
trait SeedsBurdenWarmingFixture
{
    use RebuildsClosureAnalysis;

    private const string NOW = '2026-06-15 10:00:00';

    private User $northOwner;

    private User $northGrantee;

    private User $southOwner;

    private int $northId;

    private int $southId;

    private function seedWarmingFixture(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        $this->northOwner = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'en']);
        $this->northGrantee = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'en']);
        $this->southOwner = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT], 'locale' => 'en']);
        $this->northId = $this->seedClosure($this->northOwner, 'Warm North', 'warm-north');
        $this->southId = $this->seedClosure($this->southOwner, 'Warm South', 'warm-south');
        HospitalAccessGrantFactory::createOne([
            'hospital' => HospitalFactory::find($this->northId),
            'user' => $this->northGrantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View, HospitalPermission::Statistics]),
            'createdBy' => $this->northOwner,
        ]);
    }

    private function seedClosure(User $owner, string $hospitalName, string $groupId): int
    {
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => $hospitalName,
            'state' => $state,
            'dispatchArea' => $dispatch,
            'owner' => $owner,
            'createdBy' => $owner,
        ]);
        $speciality = SpecialityFactory::createOne();
        $department = DepartmentFactory::createOne();
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $owner]);
        self::getContainer()->get(Connection::class)->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $import->getId(),
            'speciality_id' => $speciality->getId(),
            'department_id' => $department->getId(),
            'starts_at' => '2026-05-01 10:00:00',
            'ends_at' => '2026-05-01 12:00:00',
            'care_level' => 'emergency',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => $hospitalName.' unit',
            'source_group_id' => $groupId,
            'source_recorded_at' => '2026-05-01 09:00:00',
            'source_changed_at' => '2026-05-01 09:00:00',
        ]);
        $this->rebuildClosureAnalysis();

        return (int) $hospital->getId();
    }
}
