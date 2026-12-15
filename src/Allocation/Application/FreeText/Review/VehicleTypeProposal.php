<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Review;

use App\Allocation\Domain\Enum\VehiclePrefix;
use App\Allocation\Domain\Enum\VehicleType;

/**
 * The type the review proposes for a spelling (ADR 054): the type most often written in front of it, otherwise the
 * stored proposal from the middle group. A tie between prefixes keeps the stored proposal.
 */
final class VehicleTypeProposal
{
    /**
     * @param array<string, int> $prefixCounts occurrences per written prefix value (VehiclePrefix), without the ones
     *                                         written without a prefix
     */
    public static function propose(array $prefixCounts, VehicleType $stored): VehicleType
    {
        $perType = [];
        foreach ($prefixCounts as $prefix => $count) {
            $type = VehiclePrefix::tryFrom($prefix)?->vehicleType();
            if (null !== $type) {
                $perType[$type->value] = ($perType[$type->value] ?? 0) + $count;
            }
        }

        if ([] === $perType) {
            return $stored;
        }

        arsort($perType);
        $counts = array_values($perType);
        if (\count($counts) > 1 && $counts[0] === $counts[1]) {
            return $stored;
        }

        return VehicleType::from((string) array_key_first($perType));
    }
}
