<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Repository;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Repository\AllocationRepository;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class AllocationRepositoryMonthAggregationTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private AllocationRepository $repository;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->repository = self::getContainer()->get(AllocationRepository::class);
    }

    public function testCountByMonthLast12MonthsStartsAtTheFirstDayElevenMonthsBack(): void
    {
        // On 2026-07-15 the window starts on 2025-08-01 00:00.
        self::mockTime('2026-07-15 10:00:00');
        $import = $this->seedAllocationGraph();
        foreach (['2025-07-31 23:59:59', '2025-08-01 00:00:00', '2025-08-12 09:00:00', '2025-09-11 09:00:00'] as $createdAt) {
            AllocationFactory::createOne(['createdAt' => new \DateTimeImmutable($createdAt), 'import' => $import]);
        }

        $rows = $this->repository->countByMonthLast12Months();

        self::assertSame([
            ['year' => 2025, 'month' => 8, 'count' => 2],
            ['year' => 2025, 'month' => 9, 'count' => 1],
        ], $rows);
    }

    private function seedAllocationGraph(): object
    {
        UserFactory::createOne();
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        HospitalFactory::createOne();
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        OccasionFactory::createOne();
        InfectionFactory::createOne();
        IndicationRawFactory::createOne();
        IndicationNormalizedFactory::createOne();

        return ImportFactory::createOne();
    }
}
