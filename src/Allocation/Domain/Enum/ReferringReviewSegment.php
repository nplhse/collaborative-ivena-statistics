<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Enum;

/**
 * Tabs of the referring hospital review worklist (ADR 054, section 7).
 */
enum ReferringReviewSegment: string
{
    /** Open terms, with or without a proposal of the strategies. */
    case Open = 'open';

    /** Open terms that no strategy resolves for any of their allocations. */
    case WithoutProposal = 'without_proposal';

    /** Terms assigned to a hospital or marked as a place. */
    case Decided = 'decided';

    case Rejected = 'rejected';
}
