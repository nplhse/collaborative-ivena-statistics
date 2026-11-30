<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Resolver\Strategy;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\MciCase;
use App\Import\Application\DTO\AllocationRowDTO;
use App\Import\Application\DTO\MciCaseRowDTO;
use App\Import\Infrastructure\Resolver\Strategy\FlagMappingStrategy;
use PHPUnit\Framework\TestCase;

final class FlagMappingStrategyTest extends TestCase
{
    public function testCopiesTheFlagsOfTheRow(): void
    {
        $dto = new AllocationRowDTO();
        $dto->requiresResus = true;
        $dto->requiresCathlab = false;
        $dto->isCPR = true;
        $dto->isVentilated = false;
        $dto->isShock = true;
        $dto->isPregnant = false;
        $dto->isWithPhysician = true;
        $dto->isWorkAccident = true;
        $entity = new Allocation();

        new FlagMappingStrategy()->apply($entity, $dto, true);

        self::assertSame([true, false, true, false, true, false, true, true], $this->allocationFlags($entity));
    }

    public function testDefaultsMissingAllocationFlagsToFalse(): void
    {
        $entity = new Allocation();

        new FlagMappingStrategy()->apply($entity, new AllocationRowDTO(), true);

        self::assertSame([false, false, false, false, false, false, false, false], $this->allocationFlags($entity));
    }

    /**
     * MCI cases keep unknown flags unknown and have no work accident flag.
     */
    public function testKeepsMissingMciCaseFlagsUnknown(): void
    {
        $dto = new MciCaseRowDTO();
        $dto->isShock = true;
        $entity = new MciCase();

        new FlagMappingStrategy()->apply($entity, $dto, false);

        self::assertSame(
            [null, null, null, null, true, null, null],
            [
                $entity->isRequiresResus(),
                $entity->isRequiresCathlab(),
                $entity->isCPR(),
                $entity->isVentilated(),
                $entity->isShock(),
                $entity->isPregnant(),
                $entity->isWithPhysician(),
            ],
        );
    }

    /**
     * @return list<?bool>
     */
    private function allocationFlags(Allocation $entity): array
    {
        return [
            $entity->isRequiresResus(),
            $entity->isRequiresCathlab(),
            $entity->isCPR(),
            $entity->isVentilated(),
            $entity->isShock(),
            $entity->isPregnant(),
            $entity->isWithPhysician(),
            $entity->isWorkAccident(),
        ];
    }
}
