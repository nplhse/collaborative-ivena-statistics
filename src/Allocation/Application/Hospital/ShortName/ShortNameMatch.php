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

    /**
     * Whether a name that is the only one in the files of a hospital may be assigned to that hospital (#3404). A name
     * that clearly belongs to another hospital may not. A name that resembles no hospital clearly may only be the
     * first name of the hospital.
     */
    public function acceptsOnlyNameOf(int $hospitalId, bool $hospitalHasNames): bool
    {
        $isClear = $this->isCatalogName()
            || \in_array($this->outcome, [ShortNameMatchOutcome::Assigned, ShortNameMatchOutcome::NotInOwnFiles], true);

        return $isClear ? $this->bestHospitalId === $hospitalId : !$hospitalHasNames;
    }

    /** The name is a catalog name (apart from case, spacing, umlauts and punctuation). */
    public function isCatalogName(): bool
    {
        return $this->bestScore >= 1.0;
    }
}
