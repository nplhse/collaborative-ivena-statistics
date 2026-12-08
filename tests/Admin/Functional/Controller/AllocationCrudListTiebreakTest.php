<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Allocations of one import share created_at, so the admin list needs id as a second sort key (#2312).
 *
 * Fixture: 30 allocations, all created at 1 March 2026 12:00. The list shows 20 per page, so page 1 holds the 20
 * highest ids and page 2 the 10 lowest, each in descending id order; together they hold every id exactly once.
 */
#[ResetDatabase]
final class AllocationCrudListTiebreakTest extends WebTestCase
{
    use Factories;

    public function testPagesOfAllocationsWithTheSameCreationTimeHoldEveryRowOnceInIdOrder(): void
    {
        $client = self::createClient();
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'allocation-tiebreak-admin']);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        IndicationRawFactory::createOne();
        $hospital = HospitalFactory::createOne(['createdBy' => $admin]);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $admin]);
        $ids = [];
        for ($row = 0; $row < 30; ++$row) {
            $ids[] = (int) AllocationFactory::createOne([
                'hospital' => $hospital,
                'import' => $import,
                'createdAt' => new \DateTimeImmutable('2026-03-01 12:00:00'),
            ])->getId();
        }
        rsort($ids);
        $client->loginUser($admin);

        $client->request(Request::METHOD_GET, '/admin/allocation');
        self::assertResponseIsSuccessful();
        $firstPage = $this->rowIds($client);

        $client->request(Request::METHOD_GET, '/admin/allocation?page=2');
        self::assertResponseIsSuccessful();
        $secondPage = $this->rowIds($client);

        self::assertSame(\array_slice($ids, 0, 20), $firstPage);
        self::assertSame(\array_slice($ids, 20), $secondPage);
    }

    /**
     * @return list<int>
     */
    private function rowIds(KernelBrowser $client): array
    {
        return array_map(
            static fn (string $id): int => (int) $id,
            $client->getCrawler()->filter('table.datagrid tbody tr[data-id]')->extract(['data-id']),
        );
    }
}
