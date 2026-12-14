<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Resolver\Strategy;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\MciCase;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Import\Application\DTO\AllocationRowDTO;
use App\Import\Application\DTO\MciCaseRowDTO;
use App\Import\Application\Exception\InvalidEnumException;

final class EnumMappingStrategy
{
    public function apply(Allocation|MciCase $entity, AllocationRowDTO|MciCaseRowDTO $dto, bool $genderOptional, bool $urgencyOptional): void
    {
        $gender = $dto->gender;
        if (null !== $gender) {
            $genderEnum = AllocationGender::tryFrom($gender);
            if (null === $genderEnum) {
                throw InvalidEnumException::forField('gender', $gender);
            }
            $entity->setGender($genderEnum);
        } elseif (!$genderOptional) {
            throw InvalidEnumException::forField('gender', $gender);
        }

        $transportType = $dto->transportType;
        if (null !== $transportType) {
            $transportEnum = AllocationTransportType::tryFrom($transportType);
            if (null === $transportEnum) {
                throw InvalidEnumException::forField('transportType', $transportType);
            }
            $entity->setTransportType($transportEnum);
        }

        $urgency = $dto->urgency;
        if (null === $urgency) {
            if ($urgencyOptional) {
                return;
            }
            throw new \LogicException('Urgency must be integer after validation');
        }

        $urgencyEnum = AllocationUrgency::tryFrom($urgency);
        if (null === $urgencyEnum) {
            throw InvalidEnumException::forField('urgency', (string) $urgency);
        }

        $entity->setUrgency($urgencyEnum);
    }
}
