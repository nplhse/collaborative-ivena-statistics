<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

use App\Allocation\Domain\Enum\VehicleType;

/**
 * Identity of a vehicle spelling (ADR 054): regional code and call sign, or, without a code, the allocation's dispatch
 * area as an assumption and the call sign. It also carries the values a new row starts with.
 */
final readonly class VehicleKey
{
    private function __construct(
        public ?string $regionCode,
        public string $callSign,
        public ?int $assumedDispatchAreaId,
        public VehicleType $proposedType,
    ) {
    }

    /**
     * The proposed type comes from the middle group only; a written prefix is kept on the allocation's link and taken
     * into account in the review.
     */
    public static function forOccurrence(CallSignOccurrence $occurrence, int $allocationDispatchAreaId): self
    {
        return new self(
            $occurrence->regionCode,
            $occurrence->callSign,
            null === $occurrence->regionCode ? $allocationDispatchAreaId : null,
            VehicleTypeRule::fromMiddleGroup($occurrence->middleGroup()),
        );
    }

    public function cacheKey(): string
    {
        return null === $this->regionCode
            ? 'area:'.(string) $this->assumedDispatchAreaId.':'.$this->callSign
            : 'code:'.$this->regionCode.':'.$this->callSign;
    }
}
