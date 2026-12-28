<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Enum;

/**
 * Where the dispatch centre of a vehicle spelling comes from (ADR 054): the allocation's dispatch area as an
 * assumption, or assigned in the review.
 */
enum VehicleDispatchAreaBasis: string
{
    case ASSUMED = 'assumed';
    case ASSIGNED = 'assigned';
}
