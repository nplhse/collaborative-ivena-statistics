<?php

declare(strict_types=1);

namespace App\Allocation\Application\Hospital\ShortName;

final readonly class ShortNameMatch
{
    public function __construct(
        public ShortNameMatchOutcome $outcome,
        /** The most similar catalog hospital, null when the catalog is empty. */
        public ?int $bestHospitalId,
        public float $bestScore,
        public float $secondScore,
    ) {
    }

    public function assignedHospitalId(): ?int
    {
        return ShortNameMatchOutcome::Assigned === $this->outcome ? $this->bestHospitalId : null;
    }

    /** The name is a catalog name (apart from case, spacing, umlauts and punctuation). */
    public function isCatalogName(): bool
    {
        return $this->bestScore >= 1.0;
    }
}
