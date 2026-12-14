<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Repository;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class HospitalRepositoryQueryTest extends KernelTestCase
{
    use Factories;

    private HospitalRepository $repo;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->repo = $container->get(HospitalRepository::class);
    }

    /**
     * Four hospitals: three take part (since 2026-04-30, 2026-05-01 and 2026-06-15), one does not.
     */
    public function testParticipatingHospitalsAreCountedInTotalAndSinceADate(): void
    {
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        HospitalFactory::createSequence([
            ['isParticipating' => true, 'participatingSince' => new \DateTimeImmutable('2026-04-30 23:59:59')],
            ['isParticipating' => true, 'participatingSince' => new \DateTimeImmutable('2026-05-01 00:00:00')],
            ['isParticipating' => true, 'participatingSince' => new \DateTimeImmutable('2026-06-15 08:00:00')],
            ['isParticipating' => false, 'participatingSince' => null],
        ]);

        self::assertSame(
            [3, 2],
            [$this->repo->countParticipating(), $this->repo->countParticipatingSince(new \DateTimeImmutable('2026-05-01 00:00:00'))],
        );
    }

    public function testAdminSeesAllHospitals(): void
    {
        $admin = UserFactory::createOne([
            'roles' => ['ROLE_ADMIN'],
            'username' => 'admin',
        ]);

        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        HospitalFactory::createMany(3);

        $result = $this->repo->getQueryBuilderForAccessibleHospitals($admin)->getQuery()->getResult();

        self::assertCount(3, $result);
    }

    public function testRegularUsersSeeOnlyOwnedHospitals(): void
    {
        $owner = UserFactory::createOne(['username' => 'owner']);
        $other = UserFactory::createOne(['username' => 'other']);

        StateFactory::createOne();
        DispatchAreaFactory::createOne();

        $owned1 = HospitalFactory::createOne(['owner' => $owner]);
        $owned2 = HospitalFactory::createOne(['owner' => $owner]);
        HospitalFactory::createOne(['owner' => $other]);

        $qb = $this->repo->getQueryBuilderForAccessibleHospitals($owner);
        /** @var Hospital[] $result */
        $result = $qb->getQuery()->getResult();

        $ids = array_map(static fn (Hospital $h): ?int => $h->getId(), $result);
        self::assertEqualsCanonicalizing([$owned1->getId(), $owned2->getId()], $ids);
    }

    public function testFindNamesByIdsReturnsIdToNameMap(): void
    {
        UserFactory::createOne();
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospital = HospitalFactory::createOne(['name' => 'Lookup Hospital']);

        self::assertSame(
            [(int) $hospital->getId() => 'Lookup Hospital'],
            $this->repo->findNamesByIds([(int) $hospital->getId()]),
        );
    }

    public function testFindNamesByIdsWithEmptyListReturnsEmptyArray(): void
    {
        self::assertSame([], $this->repo->findNamesByIds([]));
    }

    public function testFindSubmissionRhythmsByIdsLeavesOutHospitalsWithoutAChosenRhythm(): void
    {
        $quarterly = HospitalFactory::createOne(['submissionRhythm' => SubmissionRhythm::Quarterly]);
        $yearly = HospitalFactory::createOne(['submissionRhythm' => SubmissionRhythm::Yearly]);
        $notChosen = HospitalFactory::createOne();
        HospitalFactory::createOne(['submissionRhythm' => SubmissionRhythm::Monthly]);

        $rhythms = $this->repo->findSubmissionRhythmsByIds([(int) $quarterly->getId(), (int) $yearly->getId(), (int) $notChosen->getId()]);
        ksort($rhythms);

        self::assertSame(
            [(int) $quarterly->getId() => SubmissionRhythm::Quarterly, (int) $yearly->getId() => SubmissionRhythm::Yearly],
            $rhythms,
        );
        self::assertSame([], $this->repo->findSubmissionRhythmsByIds([]));
    }

    public function testAdminSeesOnlyParticipatingHospitalsInParticipatingSummaries(): void
    {
        $admin = UserFactory::createOne([
            'roles' => ['ROLE_ADMIN'],
            'username' => 'admin',
        ]);

        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $participating = HospitalFactory::createOne();
        $nonParticipating = HospitalFactory::createOne();
        $nonParticipating->setIsParticipating(false);
        \Zenstruck\Foundry\Persistence\save($nonParticipating);

        $summaries = $this->repo->findAccessibleParticipatingHospitalSummaries($admin);
        $ids = array_column($summaries, 'id');

        self::assertSame([(int) $participating->getId()], $ids);
    }

    public function testOwnerSeesOnlyOwnedParticipatingHospitalsInParticipatingSummaries(): void
    {
        $owner = UserFactory::createOne(['username' => 'owner']);
        $other = UserFactory::createOne(['username' => 'other']);

        StateFactory::createOne();
        DispatchAreaFactory::createOne();

        $participating = HospitalFactory::createOne(['owner' => $owner]);
        $nonParticipating = HospitalFactory::createOne(['owner' => $owner]);
        $nonParticipating->setIsParticipating(false);
        \Zenstruck\Foundry\Persistence\save($nonParticipating);
        HospitalFactory::createOne(['owner' => $other]);

        $summaries = $this->repo->findAccessibleParticipatingHospitalSummaries($owner);
        $ids = array_column($summaries, 'id');

        self::assertSame([(int) $participating->getId()], $ids);
    }

    public function testGrantedUserSeesHospitalWithMatchingPermission(): void
    {
        $owner = UserFactory::createOne(['username' => 'owner']);
        $grantee = UserFactory::createOne(['username' => 'grantee', 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $other = UserFactory::createOne(['username' => 'other']);

        StateFactory::createOne();
        DispatchAreaFactory::createOne();

        $grantedHospital = HospitalFactory::createOne(['owner' => $owner, 'name' => 'Granted Hospital']);
        HospitalFactory::createOne(['owner' => $other, 'name' => 'Foreign Hospital']);

        HospitalAccessGrantFactory::createOne([
            'hospital' => $grantedHospital,
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View]),
            'createdBy' => $owner,
        ]);

        $result = $this->repo
            ->getQueryBuilderForHospitalsWithPermission($grantee, HospitalPermission::View)
            ->getQuery()
            ->getResult();

        $ids = array_map(static fn (Hospital $hospital): ?int => $hospital->getId(), $result);

        self::assertSame([$grantedHospital->getId()], $ids);
    }

    public function testFindParticipatingWithOwnerReturnsOnlyParticipatingHospitalsWithOwner(): void
    {
        $owner = UserFactory::createOne(['username' => 'reminder-owner']);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();

        $eligible = HospitalFactory::createOne([
            'owner' => $owner,
            'isParticipating' => true,
        ]);
        HospitalFactory::createOne([
            'owner' => $owner,
            'isParticipating' => false,
        ]);
        HospitalFactory::createOne([
            'owner' => null,
            'isParticipating' => true,
        ]);

        $result = $this->repo->findParticipatingWithOwner();
        $ids = array_map(static fn (Hospital $hospital): ?int => $hospital->getId(), $result);

        self::assertSame([$eligible->getId()], $ids, 'not participating and ownerless hospitals are left out');
    }

    public function testFindByDispatchAreaReturnsHospitalsOfThatAreaIncludingNonParticipating(): void
    {
        UserFactory::createOne();
        $state = StateFactory::createOne();
        $frankfurt = DispatchAreaFactory::createOne(['name' => 'Frankfurt', 'state' => $state]);
        $offenbach = DispatchAreaFactory::createOne(['name' => 'Offenbach', 'state' => $state]);

        $inArea = HospitalFactory::createOne([
            'name' => 'Klinik Frankfurt',
            'state' => $state,
            'dispatchArea' => $frankfurt,
        ]);
        $nonParticipating = HospitalFactory::createOne([
            'name' => 'Nicht teilnehmend',
            'state' => $state,
            'dispatchArea' => $frankfurt,
            'isParticipating' => false,
        ]);
        HospitalFactory::createOne([
            'name' => 'Klinik Offenbach',
            'state' => $state,
            'dispatchArea' => $offenbach,
        ]);

        $result = $this->repo->findByDispatchArea($frankfurt);
        $ids = array_map(static fn (Hospital $hospital): ?int => $hospital->getId(), $result);

        self::assertEqualsCanonicalizing([$inArea->getId(), $nonParticipating->getId()], $ids);
    }

    public function testFindIdNameMapSkipsAHospitalWithoutAName(): void
    {
        UserFactory::createOne();
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $named = HospitalFactory::createOne(['name' => 'Named Hospital']);
        $blank = HospitalFactory::createOne(['name' => 'Blank Hospital']);
        $blank->setName('');
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $names = $this->repo->findIdNameMap();

        self::assertSame('Named Hospital', $names[$named->getId()]);
        self::assertArrayNotHasKey($blank->getId(), $names);
    }
}
