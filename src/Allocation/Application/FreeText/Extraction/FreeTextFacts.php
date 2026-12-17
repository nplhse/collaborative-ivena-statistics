<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

use App\Allocation\Domain\Enum\Pathogen;

/**
 * The facts of the positive list found in one free text (ADR 054).
 */
final readonly class FreeTextFacts
{
    /**
     * @param list<CallSignOccurrence> $callSigns
     * @param list<Pathogen>           $pathogens       unique, in the order of the enum cases
     * @param bool                     $unknownPathogen an infection pattern names something on no list
     * @param list<string>             $referringTerms  normalised terms after a strong referral pattern, unique
     */
    public function __construct(
        public array $callSigns,
        public array $pathogens = [],
        public bool $unknownPathogen = false,
        public array $referringTerms = [],
    ) {
    }

    /**
     * The pathogen codes as stored in `allocation.free_text_pathogens`.
     *
     * @return list<string>
     */
    public function pathogenCodes(): array
    {
        return array_map(static fn (Pathogen $pathogen): string => $pathogen->value, $this->pathogens);
    }
}
