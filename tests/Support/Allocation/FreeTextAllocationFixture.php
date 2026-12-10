<?php

declare(strict_types=1);

namespace App\Tests\Support\Allocation;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;

/**
 * Allocations with invented free texts for the free-text evaluation tests (#1571). Never use real notes here.
 */
trait FreeTextAllocationFixture
{
    /** @var array<string, mixed> */
    private array $freeTextBase = [];

    /**
     * Reference data and the given number of hospitals; returns the hospitals.
     *
     * @return list<Hospital>
     */
    private function createFreeTextBase(int $hospitals = 1): array
    {
        $user = UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        OccasionFactory::createOne();
        IndicationRawFactory::createOne();

        $created = [];
        for ($i = 0; $i < $hospitals; ++$i) {
            $created[] = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $dispatchArea, 'createdBy' => $user]);
        }
        $import = ImportFactory::createOne(['hospital' => $created[0], 'createdBy' => $user]);
        $this->freeTextBase = [
            'hospital' => $created[0],
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'import' => $import,
            'createdAt' => new \DateTimeImmutable('2026-05-10 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-05-10 10:30:00'),
            'transportType' => AllocationTransportType::GROUND,
            'isWithPhysician' => false,
        ];

        return $created;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function allocationWithNotes(?string $notes, array $attributes = []): void
    {
        AllocationFactory::createOne([...$this->freeTextBase, 'notes' => $notes, ...$attributes]);
    }
}
