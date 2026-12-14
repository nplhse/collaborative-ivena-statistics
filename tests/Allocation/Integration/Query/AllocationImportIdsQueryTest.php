<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Query;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Query\AllocationImportIdsQuery;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class AllocationImportIdsQueryTest extends KernelTestCase
{
    use Factories;

    public function testListsNoImportsWithoutAllocations(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne();
        $hospital = HospitalFactory::createOne(['createdBy' => $user]);
        ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);

        $ids = $this->query()->importIdsWithAllocations();

        self::assertSame([], $ids);
    }

    /**
     * Fixture: three imports in the order low, high, empty. The allocations are written high, low, high,
     * so the table order differs from the id order.
     * Expected: [low, high], each once and ascending; the import without allocations is missing.
     */
    public function testListsEachImportWithAllocationsOnceInAscendingOrder(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $dispatchArea, 'createdBy' => $user]);
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        OccasionFactory::createOne();
        IndicationRawFactory::createOne();
        $low = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        $high = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        $base = ['hospital' => $hospital, 'state' => $state, 'dispatchArea' => $dispatchArea];
        AllocationFactory::createOne([...$base, 'import' => $high]);
        AllocationFactory::createOne([...$base, 'import' => $low]);
        AllocationFactory::createOne([...$base, 'import' => $high]);

        $ids = $this->query()->importIdsWithAllocations();

        self::assertSame([(int) $low->getId(), (int) $high->getId()], $ids);
    }

    private function query(): AllocationImportIdsQuery
    {
        return self::getContainer()->get(AllocationImportIdsQuery::class);
    }
}
