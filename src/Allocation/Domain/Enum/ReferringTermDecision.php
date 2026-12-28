<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Enum;

/**
 * What the review decided about a referring hospital term (ADR 054, section 7). An open term has no decision.
 */
enum ReferringTermDecision: string
{
    /** The term means one catalog hospital. */
    case HOSPITAL = 'hospital';

    /** The term is a place; its hospital follows from the place and the receiving hospital. */
    case PLACE = 'place';

    /** The term means no catalog hospital; its links are deleted. */
    case REJECTED = 'rejected';
}
