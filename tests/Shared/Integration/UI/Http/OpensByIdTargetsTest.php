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
use Symfony\Component\Filesystem\Filesystem;

/**
 * Every Explore detail page is marked with #[OpensById], so an admin can open it by its numeric ID (#1354).
 *
 * The type map is cached in a file and only scanned from the routes when that file is missing. The class uses its
 * own empty cache directory, so the first test always scans the routes (instead of depending on the state of
 * var/cache/test) and the scan, which takes over a second, runs once per class rather than once per test.
 */
final class OpensByIdTargetsTest extends KernelTestCase
{
    private static string $cacheDir;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$cacheDir = sys_get_temp_dir().'/opens-by-id-'.bin2hex(random_bytes(4));
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        new Filesystem()->remove(self::$cacheDir);
        parent::tearDownAfterClass();
    }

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
        $targets = $this->targets();

        $target = $targets->find($type);

        self::assertNotNull($target, \sprintf('/explore/%s/{id} has no #[OpensById] detail route.', $type));
        self::assertSame($route, $target->route);
        self::assertSame($entity, $target->entity);
        self::assertSame($parameter, $target->parameter);
    }

    public function testAnObjectTypeWithoutDetailPageHasNoTarget(): void
    {
        self::bootKernel();

        $target = $this->targets()->find('unknown');

        self::assertNull($target);
    }

    public function testTheSecondLookupReadsTheCachedMap(): void
    {
        self::bootKernel();
        $this->targets()->find('hospital');

        $target = $this->targets()->find('hospital');

        self::assertSame('app_explore_hospital_show', $target?->route);
        self::assertFileExists(self::$cacheDir.'/opens_by_id_targets.php');
    }

    private function targets(): OpensByIdTargets
    {
        $container = self::getContainer();

        return new OpensByIdTargets($container->get('router'), $container->get('config_cache_factory'), self::$cacheDir);
    }
}
