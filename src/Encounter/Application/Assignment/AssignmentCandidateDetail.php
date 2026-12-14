<?php

declare(strict_types=1);

namespace App\Encounter\Application\Assignment;

use App\Encounter\Contract\Assignment\CandidateReason;

/**
 * A candidate encounter of an open conflict with the core data to compare (#1402). Everything but id and reason is
 * null when the encounter is gone.
 *
 * @psalm-suppress PossiblyUnusedProperty Read by the conflict detail page.
 */
final readonly class AssignmentCandidateDetail
{
    public function __construct(
        public int $encounterId,
        public CandidateReason $reason,
        public ?string $link,
        public ?\DateTimeImmutable $anchorAt,
        public ?int $age,
        public ?string $sex,
        public ?string $caseKey,
        public ?ConflictAllocation $allocation,
    ) {
    }

    public function exists(): bool
    {
        return $this->anchorAt instanceof \DateTimeImmutable;
    }
}
