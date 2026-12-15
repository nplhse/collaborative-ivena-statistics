<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

/**
 * The facts of the positive list found in one free text (ADR 054).
 */
final readonly class FreeTextFacts
{
    /**
     * @param list<CallSignOccurrence> $callSigns
     */
    public function __construct(
        public array $callSigns,
    ) {
    }
}
