<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Matching\CarryOver;

use Cois\Plugin\EdVisit\Domain\Enum\MatchStatus;
use Cois\Plugin\EdVisit\Domain\Enum\ValidationStratum;
use Cois\Plugin\EdVisit\Domain\Enum\ValidationVerdict;

/**
 * One kept match validation item as read from `encounter_match_carry_over_validation_item` (ADR 050).
 */
final readonly class CarryOverValidationItem
{
    public function __construct(
        public int $id,
        public int $sourceItemId,
        public int $sourceAllocationId,
        public int $sampleId,
        public int $position,
        public ValidationStratum $stratum,
        public ?string $band,
        public ?int $encounterId,
        public ?MatchStatus $sampledStatus,
        public ?float $score,
        public ?int $points,
        public ?int $pass,
        public ?string $matcherVersion,
        public ?int $plausibilitySnapshotId,
        public ?bool $plausibilityDecisive,
        public ?ValidationVerdict $verdict,
        public ?int $replacementEncounterId,
        public ?int $decidedById,
        public ?\DateTimeImmutable $decidedAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $int = static fn (mixed $value): ?int => null === $value ? null : (int) $value;

        return new self(
            id: (int) $row['id'],
            sourceItemId: (int) $row['source_item_id'],
            sourceAllocationId: (int) $row['source_allocation_id'],
            sampleId: (int) $row['sample_id'],
            position: (int) $row['position'],
            stratum: ValidationStratum::from((string) $row['stratum']),
            band: null === $row['band'] ? null : (string) $row['band'],
            encounterId: $int($row['encounter_id']),
            sampledStatus: null === $row['sampled_status'] ? null : MatchStatus::from((string) $row['sampled_status']),
            score: null === $row['score'] ? null : (float) $row['score'],
            points: $int($row['points']),
            pass: $int($row['pass']),
            matcherVersion: null === $row['matcher_version'] ? null : (string) $row['matcher_version'],
            plausibilitySnapshotId: $int($row['plausibility_snapshot_id']),
            plausibilityDecisive: null === $row['plausibility_decisive'] ? null : (bool) $row['plausibility_decisive'],
            verdict: null === $row['verdict'] ? null : ValidationVerdict::from((string) $row['verdict']),
            replacementEncounterId: $int($row['replacement_encounter_id']),
            decidedById: $int($row['decided_by_id']),
            decidedAt: null === $row['decided_at'] ? null : new \DateTimeImmutable((string) $row['decided_at']),
        );
    }
}
