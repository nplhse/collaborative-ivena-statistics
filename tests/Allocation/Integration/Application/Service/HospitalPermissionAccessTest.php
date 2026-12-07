<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Application\Service;

use App\Allocation\Application\Service\HospitalPermissionAccess;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalAccessGrant;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class HospitalPermissionAccessTest extends KernelTestCase
{
    use Factories;

    private HospitalPermissionAccess $access;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->access = self::getContainer()->get(HospitalPermissionAccess::class);
    }

    public function testOwnerHasAllPermissions(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = $this->createHospitalForOwner($owner);

        self::assertTrue($this->access->hasPermission($owner, (int) $hospital->getId(), HospitalPermission::Import));
        self::assertTrue($this->access->hasPermission($owner, (int) $hospital->getId(), HospitalPermission::Benchmarking));
        self::assertTrue($this->access->canManageAccessGrants($owner, $hospital));
    }

    public function testIsOwnerOnlyForTheOwner(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $other = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = $this->createHospitalForOwner($owner);

        self::assertSame([true, false], [$this->access->isOwner($owner, $hospital), $this->access->isOwner($other, $hospital)]);
    }

    public function testNobodyOwnsAHospitalWithoutOwner(): void
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);

        self::assertFalse($this->access->isOwner($user, new Hospital()));
    }

    public function testUnsavedUsersAreNotTheOwner(): void
    {
        // Both ids are null; that must not count as the same person (#1870).
        $hospital = new Hospital();
        $hospital->setOwner(new User());

        self::assertFalse($this->access->isOwner(new User(), $hospital));
    }

    public function testGrantUserHasOnlyAssignedPermissions(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = $this->createHospitalForOwner($owner);

        HospitalAccessGrantFactory::createOne([
            'hospital' => $hospital,
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([
                HospitalPermission::View,
                HospitalPermission::Statistics,
            ]),
            'createdBy' => $owner,
        ]);

        $hospitalId = (int) $hospital->getId();

        self::assertTrue($this->access->hasPermission($grantee, $hospitalId, HospitalPermission::Statistics));
        self::assertFalse($this->access->hasPermission($grantee, $hospitalId, HospitalPermission::Benchmarking));
        self::assertFalse($this->access->hasPermission($grantee, $hospitalId, HospitalPermission::Import));
        self::assertFalse($this->access->canManageAccessGrants($grantee, $hospital));
    }

    public function testResolveHospitalIdsWithImportPermission(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = $this->createHospitalForOwner($owner);
        $foreign = $this->createHospitalForOwner(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]));

        HospitalAccessGrantFactory::createOne([
            'hospital' => $hospital,
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::Import]),
            'createdBy' => $owner,
        ]);

        $ids = $this->access->resolveHospitalIdsWithPermission($grantee, HospitalPermission::Import);

        self::assertSame([(int) $hospital->getId()], $ids);
        self::assertNotContains((int) $foreign->getId(), $ids);
    }

    public function testAdminCanEditAndManageAccessGrantsForForeignHospital(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $admin = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]);
        $hospital = $this->createHospitalForOwner($owner);

        self::assertTrue($this->access->canEditHospital($admin, $hospital));
        self::assertTrue($this->access->canManageAccessGrants($admin, $hospital));
    }

    public function testAdminHasPermissionOnForeignHospitalWithoutGrant(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $admin = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]);
        $hospital = $this->createHospitalForOwner($owner);

        self::assertTrue($this->access->hasPermission($admin, (int) $hospital->getId(), HospitalPermission::Import));
        self::assertTrue($this->access->hasPermission($admin, (int) $hospital->getId(), HospitalPermission::Benchmarking));
    }

    public function testHasPermissionFalseWhenNoGrantAndNotOwner(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $intruder = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = $this->createHospitalForOwner($owner);

        self::assertFalse($this->access->hasPermission($intruder, (int) $hospital->getId(), HospitalPermission::View));
    }

    public function testHasPermissionFalseForUnknownHospitalId(): void
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);

        self::assertFalse($this->access->hasPermission($user, 999_999_999, HospitalPermission::View));
    }

    public function testHasPermissionFalseForWrongHospital(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospitalA = $this->createHospitalForOwner($owner);
        $hospitalB = $this->createHospitalForOwner($owner);

        HospitalAccessGrantFactory::createOne([
            'hospital' => $hospitalA,
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View]),
            'createdBy' => $owner,
        ]);

        self::assertTrue($this->access->hasPermission($grantee, (int) $hospitalA->getId(), HospitalPermission::View));
        self::assertFalse($this->access->hasPermission($grantee, (int) $hospitalB->getId(), HospitalPermission::View));
    }

    public function testCanEditHospitalDeniedForGranteeWithViewGrant(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = $this->createHospitalForOwner($owner);

        HospitalAccessGrantFactory::createOne([
            'hospital' => $hospital,
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View]),
            'createdBy' => $owner,
        ]);

        self::assertFalse($this->access->canEditHospital($grantee, $hospital));
        self::assertFalse($this->access->canManageAccessGrants($grantee, $hospital));
    }

    public function testResolvedIdsAreKeptPerUser(): void
    {
        $ownerA = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $ownerB = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospitalA = $this->createHospitalForOwner($ownerA);
        $hospitalB = $this->createHospitalForOwner($ownerB);

        $idsA = $this->access->resolveHospitalIdsWithPermission($ownerA, HospitalPermission::Statistics);
        $idsB = $this->access->resolveHospitalIdsWithPermission($ownerB, HospitalPermission::Statistics);

        self::assertSame([[(int) $hospitalA->getId()], [(int) $hospitalB->getId()]], [$idsA, $idsB]);
    }

    public function testResolvedIdsAreKeptPerPermission(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = $this->createHospitalForOwner($owner);
        $this->grant($hospital, $grantee, $owner, [HospitalPermission::View, HospitalPermission::Statistics]);

        $statistics = $this->access->resolveHospitalIdsWithPermission($grantee, HospitalPermission::Statistics);
        $benchmarking = $this->access->resolveHospitalIdsWithPermission($grantee, HospitalPermission::Benchmarking);

        self::assertSame([[(int) $hospital->getId()], []], [$statistics, $benchmarking]);
    }

    public function testResolvedIdsFollowAGrantAddedLaterInTheRequest(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = $this->createHospitalForOwner($owner);
        $before = $this->access->resolveHospitalIdsWithPermission($grantee, HospitalPermission::Statistics);

        $this->grant($hospital, $grantee, $owner, [HospitalPermission::View, HospitalPermission::Statistics]);

        self::assertSame([[], [(int) $hospital->getId()]], [$before, $this->access->resolveHospitalIdsWithPermission($grantee, HospitalPermission::Statistics)]);
    }

    public function testResolvedIdsFollowAGrantRevokedLaterInTheRequest(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = $this->createHospitalForOwner($owner);
        $grant = $this->grant($hospital, $grantee, $owner, [HospitalPermission::View, HospitalPermission::Statistics]);
        $before = $this->access->resolveHospitalIdsWithPermission($grantee, HospitalPermission::Statistics);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->remove($entityManager->find(HospitalAccessGrant::class, $grant->getId()));
        $entityManager->flush();

        self::assertSame([[(int) $hospital->getId()], []], [$before, $this->access->resolveHospitalIdsWithPermission($grantee, HospitalPermission::Statistics)]);
    }

    public function testResolvedIdsFollowAnOwnerChangeLaterInTheRequest(): void
    {
        $previousOwner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $newOwner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = $this->createHospitalForOwner($previousOwner);
        $before = $this->access->resolveHospitalIdsWithPermission($newOwner, HospitalPermission::Statistics);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->find(Hospital::class, $hospital->getId())?->setOwner($entityManager->find(User::class, $newOwner->getId()));
        $entityManager->flush();

        self::assertSame([[], [(int) $hospital->getId()]], [$before, $this->access->resolveHospitalIdsWithPermission($newOwner, HospitalPermission::Statistics)]);
    }

    public function testResetForgetsTheResolvedIds(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = $this->createHospitalForOwner($owner);
        $grant = $this->grant($hospital, $grantee, $owner, [HospitalPermission::View, HospitalPermission::Statistics]);
        $this->access->resolveHospitalIdsWithPermission($grantee, HospitalPermission::Statistics);
        // A write past Doctrine, as by a second request: the memo of this request does not see it.
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE hospital_access_grant SET permissions = 1 WHERE id = ?', [$grant->getId()]);
        $remembered = $this->access->resolveHospitalIdsWithPermission($grantee, HospitalPermission::Statistics);

        $this->access->reset();

        self::assertSame([[(int) $hospital->getId()], []], [$remembered, $this->access->resolveHospitalIdsWithPermission($grantee, HospitalPermission::Statistics)]);
    }

    public function testTheKernelResetForgetsTheResolvedIds(): void
    {
        $owner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $grantee = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $hospital = $this->createHospitalForOwner($owner);
        $grant = $this->grant($hospital, $grantee, $owner, [HospitalPermission::View, HospitalPermission::Statistics]);
        $this->access->resolveHospitalIdsWithPermission($grantee, HospitalPermission::Statistics);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE hospital_access_grant SET permissions = 1 WHERE id = ?', [$grant->getId()]);

        // What a worker runs between two requests or Messenger messages (`kernel.reset`).
        self::getContainer()->get('services_resetter')->reset();

        self::assertSame([], $this->access->resolveHospitalIdsWithPermission($grantee, HospitalPermission::Statistics));
    }

    /**
     * @param list<HospitalPermission> $permissions
     */
    private function grant(object $hospital, object $user, object $createdBy, array $permissions): HospitalAccessGrant
    {
        return HospitalAccessGrantFactory::createOne([
            'hospital' => $hospital,
            'user' => $user,
            'permissions' => HospitalPermissionMask::fromPermissions($permissions),
            'createdBy' => $createdBy,
        ]);
    }

    private function createHospitalForOwner(object $owner): object
    {
        StateFactory::createOne();
        DispatchAreaFactory::createOne();

        return HospitalFactory::createOne([
            'owner' => $owner,
            'createdBy' => UserFactory::createOne(),
        ]);
    }
}
