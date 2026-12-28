<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Enum;

/**
 * The strategy that resolved a referring hospital term of an allocation to a hospital (ADR 054, section 7), stored as
 * `allocation_referring_term.resolved_by`.
 */
enum ReferringResolution: string
{
    case DECISION = 'decision';
    case CATALOG_NAME = 'catalog_name';
    case CATALOG_PLACE = 'catalog_place';
    case PLACE_WITHOUT_RECEIVING = 'place_without_receiving';
}
