<?php

declare(strict_types=1);

namespace App\Allocation\Application\Filter;

use App\Allocation\Domain\Entity\AllocationVehicle;
use App\Allocation\Domain\Enum\VehicleStatus;
use App\Allocation\Domain\Enum\VehicleType;
use Doctrine\ORM\QueryBuilder;

/**
 * Filter "Vehicle" of the allocation list (ADR 054): allocations whose free text names a confirmed vehicle, of any type
 * (`any`) or of one type. An alias counts with the type and status of the spelling it points to. Open and rejected
 * spellings never count; an unknown value is dropped like a missing one.
 */
final class VehicleFilterRule
{
    public const string ANY = 'any';

    /**
     * @return list<VehicleType> the types offered as a filter value, without "unknown"
     */
    public static function types(): array
    {
        return array_values(array_filter(VehicleType::cases(), static fn (VehicleType $type): bool => VehicleType::UNKNOWN !== $type));
    }

    /**
     * @return VehicleType|self::ANY|null
     */
    public static function fromQuery(?string $value): VehicleType|string|null
    {
        if (self::ANY === $value) {
            return self::ANY;
        }

        $type = null === $value ? null : VehicleType::tryFrom($value);

        return VehicleType::UNKNOWN === $type ? null : $type;
    }

    public static function apply(QueryBuilder $qb, string $alias, VehicleType|string $filter): void
    {
        $typed = $filter instanceof VehicleType;
        $own = 'vf_v.aliasOf IS NULL AND vf_v.status = :vehicleFilterStatus'.($typed ? ' AND vf_v.type = :vehicleFilterType' : '');
        $canonical = 'vf_c.status = :vehicleFilterStatus'.($typed ? ' AND vf_c.type = :vehicleFilterType' : '');

        $qb->andWhere(sprintf(
            'EXISTS (SELECT 1 FROM %s vf_av JOIN vf_av.vehicle vf_v LEFT JOIN vf_v.aliasOf vf_c WHERE vf_av.allocation = %s AND ((%s) OR (%s)))',
            AllocationVehicle::class,
            $alias,
            $own,
            $canonical,
        ))->setParameter('vehicleFilterStatus', VehicleStatus::CONFIRMED->value);

        if ($typed) {
            $qb->setParameter('vehicleFilterType', $filter->value);
        }
    }
}
