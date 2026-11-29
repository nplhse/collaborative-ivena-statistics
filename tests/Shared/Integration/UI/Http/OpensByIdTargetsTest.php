<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\UI\Http;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Assignment;
use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\IndicationGroup;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Domain\Entity\Infection;
use App\Allocation\Domain\Entity\MciCase;
use App\Allocation\Domain\Entity\Occasion;
use App\Allocation\Domain\Entity\SecondaryTransport;
use App\Allocation\Domain\Entity\Speciality;
use App\Allocation\Domain\Entity\State;
use App\Shared\UI\Http\Controller\OpensByIdTargets;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Every Explore detail page is marked with #[OpensById], so an admin can open it by its numeric ID (#1354). */
final class OpensByIdTargetsTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, string, class-string, string}>
     */
    public static function detailPageProvider(): iterable
    {
        yield 'allocation' => ['allocation', 'app_explore_allocation_show', Allocation::class, 'publicId'];
        yield 'assignment' => ['assignment', 'app_explore_assignment_show', Assignment::class, 'publicId'];
        yield 'department' => ['department', 'app_explore_department_show', Department::class, 'publicId'];
        yield 'dispatch_area' => ['dispatch_area', 'app_explore_dispatch_area_show', DispatchArea::class, 'publicId'];
        yield 'hospital' => ['hospital', 'app_explore_hospital_show', Hospital::class, 'publicId'];
        yield 'indication' => ['indication', 'app_explore_indication_show', IndicationNormalized::class, 'publicId'];
        yield 'indication_group' => ['indication_group', 'app_explore_indication_group_show', IndicationGroup::class, 'publicId'];
        yield 'infection' => ['infection', 'app_explore_infection_show', Infection::class, 'publicId'];
        yield 'mci_case' => ['mci_case', 'app_explore_mci_case_show', MciCase::class, 'publicId'];
        yield 'occasion' => ['occasion', 'app_explore_occasion_show', Occasion::class, 'publicId'];
        yield 'secondary_transport' => ['secondary_transport', 'app_explore_secondary_transport_show', SecondaryTransport::class, 'publicId'];
        yield 'speciality' => ['speciality', 'app_explore_speciality_show', Speciality::class, 'publicId'];
        yield 'state' => ['state', 'app_explore_state_show', State::class, 'publicId'];
        yield 'user' => ['user', 'app_explore_user_show', User::class, 'username'];
    }

    /**
     * @param class-string $entity
     */
    #[DataProvider('detailPageProvider')]
    public function testEveryExploreDetailPageOpensById(string $type, string $route, string $entity, string $parameter): void
    {
        self::bootKernel();
        $targets = self::getContainer()->get(OpensByIdTargets::class);

        $target = $targets->find($type);

        self::assertNotNull($target, \sprintf('/explore/%s/{id} has no #[OpensById] detail route.', $type));
        self::assertSame($route, $target->route);
        self::assertSame($entity, $target->entity);
        self::assertSame($parameter, $target->parameter);
    }
}
