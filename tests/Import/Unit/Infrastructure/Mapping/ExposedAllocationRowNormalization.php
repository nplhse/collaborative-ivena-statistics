<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Mapping;

use App\Import\Infrastructure\Mapping\AllocationRowNormalizationTrait;

/**
 * Uses AllocationRowNormalizationTrait and makes its methods public, so the trait can be tested on its own.
 */
final class ExposedAllocationRowNormalization
{
    use AllocationRowNormalizationTrait {
        getStringOrNull as public;
        combineDateAndTime as public;
        normalizeImportDatePart as public;
        normalizeAge as public;
        normalizeBoolean as public;
        normalizeGender as public;
        normalizeTransportType as public;
        normalizeUrgencyFromPZC as public;
        normalizeCodeFromPZC as public;
        normalizeIndication as public;
        normalizeInfection as public;
        normalizeDispatchArea as public;
        normalizeAssessmentAirway as public;
        normalizeAssessmentBreathing as public;
        normalizeAssessmentCirculation as public;
        normalizeAssessmentDisability as public;
    }
}
