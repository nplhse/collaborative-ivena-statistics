<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText;

/**
 * What a free-text pattern looks for (#1571).
 */
enum FreeTextPatternCategory: string
{
    /** Candidate fact for the positive list: may be extracted into a structured field later. */
    case CANDIDATE_FACT = 'candidate_fact';

    /** Indicator of personal data: must never be extracted, only counted. */
    case PERSONAL_DATA = 'personal_data';
}
