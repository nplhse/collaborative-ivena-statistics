<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Matching\CarryOver;

use Cois\Plugin\EdVisit\Domain\Enum\AnchorSource;
use Cois\Plugin\EdVisit\Domain\Enum\MatchStatus;

/**
 * One kept decision as read from `encounter_match_carry_over_item` (ADR 050).
 */
final readonly class CarryOverItem
{
    /**
     * @param array<string, int> $contributions
     */
    public function __construct(
        public int $id,
        public int $sourceAllocationId,
        public int $encounterId,
        public MatchStatus $status,
        public bool $conflict,
        public ?float $score,
        public ?int $points,
        public array $contributions,
        public ?int $pass,
        public ?string $matcherVersion,
        public AnchorSource $timeAnchor,
        public int $timeDifferenceMinutes,
        public ?int $plausibilitySnapshotId,
        public ?string $plausibilityLevel,
        public bool $plausibilityDecisive,
        public ?int $decidedById,
        public \DateTimeImmutable $decidedAt,
        public \DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        /** @var array<string, int> $contributions */
        $contributions = json_decode((string) $row['contributions'], true, 512, \JSON_THROW_ON_ERROR);

        return new self(
            id: (int) $row['id'],
            sourceAllocationId: (int) $row['source_allocation_id'],
            encounterId: (int) $row['encounter_id'],
            status: MatchStatus::from((string) $row['status']),
            conflict: (bool) $row['conflict'],
            score: null === $row['score'] ? null : (float) $row['score'],
            points: null === $row['points'] ? null : (int) $row['points'],
            contributions: $contributions,
            pass: null === $row['pass'] ? null : (int) $row['pass'],
            matcherVersion: null === $row['matcher_version'] ? null : (string) $row['matcher_version'],
            timeAnchor: AnchorSource::from((string) $row['time_anchor']),
            timeDifferenceMinutes: (int) $row['time_difference_minutes'],
            plausibilitySnapshotId: null === $row['plausibility_snapshot_id'] ? null : (int) $row['plausibility_snapshot_id'],
            plausibilityLevel: null === $row['plausibility_level'] ? null : (string) $row['plausibility_level'],
            plausibilityDecisive: (bool) $row['plausibility_decisive'],
            decidedById: null === $row['decided_by_id'] ? null : (int) $row['decided_by_id'],
            decidedAt: new \DateTimeImmutable((string) $row['decided_at']),
            createdAt: new \DateTimeImmutable((string) $row['created_at']),
        );
    }
}
