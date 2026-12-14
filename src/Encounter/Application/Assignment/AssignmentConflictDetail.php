<?php

declare(strict_types=1);

namespace App\Encounter\Application\Assignment;

use App\Encounter\Contract\Assignment\AssignmentKind;

/**
 * One open assignment conflict for its detail page (#1402): the record, what its import asked for (case key,
 * allocation, time) and the candidates with their core data.
 *
 * @psalm-suppress PossiblyUnusedProperty Read by the conflict detail page.
 */
final readonly class AssignmentConflictDetail
{
    /**
     * @param list<AssignmentCandidateDetail> $candidates
     */
    public function __construct(
        public int $id,
        public string $schema,
        public string $recordId,
        public AssignmentKind $kind,
        public int $importId,
        public string $importName,
        public \DateTimeImmutable $createdAt,
        public ?string $caseKey,
        public ?\DateTimeImmutable $requestedAt,
        public ?ConflictAllocation $requestedAllocation,
        public array $candidates,
    ) {
    }

    /**
     * The state the reviewer sees, posted back with the decision (stale check of the decider).
     *
     * @psalm-suppress PossiblyUnusedMethod Called by the conflict detail page template.
     */
    public function state(): AssignmentState
    {
        return new AssignmentState($this->kind, array_map(static fn (AssignmentCandidateDetail $candidate): int => $candidate->encounterId, $this->candidates));
    }
}
