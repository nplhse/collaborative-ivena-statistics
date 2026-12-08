<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Benchmarking;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Statistics\UI\Application\StatisticsFilterFormChoiceProvider;
use App\Statistics\UI\Application\StatisticsFilterSide;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The hospital choices of the "my hospitals" scope list exactly the participating hospitals the user may use with
 * the permission of the side (#2313). Fixture, for one participant:
 *
 * - "Alpha" owned, participating
 * - "Bravo" grant View + Statistics, participating
 * - "Charlie" grant View + Statistics + Benchmarking, participating (Benchmarking requires Statistics)
 * - "Delta" grant View only, participating
 * - "Echo" grant View + Statistics + Benchmarking, not participating
 * - "Foxtrot" no relation, participating
 *
 * Primary side (Statistics): Alpha, Bravo, Charlie. Comparison side (Benchmarking): Alpha, Charlie. Owners hold every
 * permission; Delta lacks the permission, Echo does not participate, Foxtrot is someone else's.
 */
#[ResetDatabase]
final class StatisticsFilterFormHospitalChoicesPermissionTest extends KernelTestCase
{
    use Factories;

    public function testThePrimarySideListsTheParticipatingHospitalsWithTheStatisticsPermission(): void
    {
        [$user, $ids] = $this->seed();

        self::assertSame(
            ['' => 'All hospitals', (string) $ids['Alpha'] => 'Alpha', (string) $ids['Bravo'] => 'Bravo', (string) $ids['Charlie'] => 'Charlie'],
            $this->choices($user, StatisticsFilterSide::Primary),
        );
    }

    public function testTheComparisonSideListsTheParticipatingHospitalsWithTheBenchmarkingPermission(): void
    {
        [$user, $ids] = $this->seed();

        self::assertSame(
            ['' => 'All hospitals', (string) $ids['Alpha'] => 'Alpha', (string) $ids['Charlie'] => 'Charlie'],
            $this->choices($user, StatisticsFilterSide::Comparison),
        );
    }

    public function testAnExplicitPermissionOverridesTheSide(): void
    {
        [$user, $ids] = $this->seed();

        self::assertSame(
            ['' => 'All hospitals', (string) $ids['Alpha'] => 'Alpha', (string) $ids['Charlie'] => 'Charlie'],
            $this->choices($user, StatisticsFilterSide::Primary, HospitalPermission::Benchmarking),
        );
    }

    public function testAUserWithoutTheParticipantRoleGetsNoChoices(): void
    {
        [, $ids] = $this->seed();
        $viewer = UserFactory::createOne(['roles' => ['ROLE_USER']]);
        HospitalAccessGrantFactory::createOne([
            'hospital' => HospitalFactory::find($ids['Bravo']),
            'user' => $viewer,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View, HospitalPermission::Statistics]),
        ]);

        self::assertSame([], $this->choices($viewer, StatisticsFilterSide::Primary));
    }

    public function testAnAdministratorSeesEveryParticipatingHospital(): void
    {
        [, $ids] = $this->seed();
        $admin = UserFactory::new()->asAdmin()->create();

        $expected = ['' => 'All hospitals'];
        foreach (['Alpha', 'Bravo', 'Charlie', 'Delta', 'Foxtrot'] as $name) {
            $expected[(string) $ids[$name]] = $name;
        }
        self::assertSame($expected, $this->choices($admin, StatisticsFilterSide::Primary));
    }

    /**
     * @return array<int|string, string>
     */
    private function choices(User $user, StatisticsFilterSide $side, ?HospitalPermission $permission = null): array
    {
        self::bootKernel();

        return self::getContainer()->get(StatisticsFilterFormChoiceProvider::class)
            ->scopeDetailChoices('my_hospitals', $user, $side, 'en', hospitalPermission: $permission);
    }

    /**
     * @return array{0: User, 1: array<string, int>}
     */
    private function seed(): array
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $other = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $ids = [];
        $ids['Alpha'] = (int) HospitalFactory::createOne(['name' => 'Alpha', 'owner' => $user, 'isParticipating' => true])->getId();
        $grants = [
            'Bravo' => [[HospitalPermission::View, HospitalPermission::Statistics], true],
            'Charlie' => [[HospitalPermission::View, HospitalPermission::Statistics, HospitalPermission::Benchmarking], true],
            'Delta' => [[HospitalPermission::View], true],
            'Echo' => [[HospitalPermission::View, HospitalPermission::Statistics, HospitalPermission::Benchmarking], false],
        ];
        foreach ($grants as $name => [$permissions, $participating]) {
            $hospital = HospitalFactory::createOne(['name' => $name, 'owner' => $other, 'isParticipating' => $participating]);
            $ids[$name] = (int) $hospital->getId();
            HospitalAccessGrantFactory::createOne([
                'hospital' => $hospital,
                'user' => $user,
                'permissions' => HospitalPermissionMask::fromPermissions($permissions),
            ]);
        }
        $ids['Foxtrot'] = (int) HospitalFactory::createOne(['name' => 'Foxtrot', 'owner' => $other, 'isParticipating' => true])->getId();

        return [$user, $ids];
    }
}
