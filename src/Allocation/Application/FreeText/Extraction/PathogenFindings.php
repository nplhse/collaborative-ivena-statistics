<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

use App\Allocation\Domain\Enum\Pathogen;

/**
 * The pathogens of the positive list named in one free text, and whether an infection pattern names something that
 * is on no list (ADR 054). The unknown word itself is never kept.
 */
final readonly class PathogenFindings
{
    /**
     * @param list<Pathogen> $pathogens unique, in the order of the enum cases
     */
    public function __construct(
        public array $pathogens,
        public bool $unknownCandidate,
    ) {
    }
}
