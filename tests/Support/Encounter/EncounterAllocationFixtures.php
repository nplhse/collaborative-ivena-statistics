<?php

declare(strict_types=1);

namespace App\Tests\Support\Encounter;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Encounter\Contract\Assignment\EncounterAllocationAssignmentsInterface;
use App\Import\Domain\Entity\Import;

/**
 * IVENA allocations and their assignment to encounters, without a schema plugin (#2714). Needs a booted kernel and
 * Foundry's PHPUnit extension.
 */
trait EncounterAllocationFixtures
{
    /**
     * Allocation of $import arriving on 12 October 2026 at $arrival (`HH:MM`).
     */
    private function allocationAt(Hospital $hospital, Import $import, string $arrival, AllocationGender $gender = AllocationGender::FEMALE, int $age = 70, ?int $pzc = null): Allocation
    {
        $arrivalAt = new \DateTimeImmutable('2026-10-12 '.$arrival);

        return AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'dispatchArea' => $hospital->getDispatchArea(),
            'state' => $hospital->getState(),
            'createdAt' => $arrivalAt->modify('-30 minutes'),
            'arrivalAt' => $arrivalAt,
            'gender' => $gender,
            'age' => $age,
            'isWithPhysician' => false,
            'isWorkAccident' => false,
            'speciality' => SpecialityFactory::createOne(),
            'department' => DepartmentFactory::createOne(),
            'assignment' => AssignmentFactory::createOne(),
            'indicationRaw' => IndicationRawFactory::createOne(),
            'indicationNormalized' => null === $pzc ? null : IndicationNormalizedFactory::createOne(['code' => $pzc]),
            'infection' => null,
            'occasion' => null,
            'secondaryTransport' => null,
            'assessment' => null,
        ]);
    }

    /**
     * Assigns the allocation to the encounter through the core contract, as a schema's matching would.
     */
    private function assignAllocation(int $allocationId, int $encounterId, ?int $userId = null): void
    {
        $assignments = self::getContainer()->get(EncounterAllocationAssignmentsInterface::class);
        self::assertInstanceOf(EncounterAllocationAssignmentsInterface::class, $assignments);
        $assignments->apply([$encounterId => $allocationId], $userId);
    }
}
