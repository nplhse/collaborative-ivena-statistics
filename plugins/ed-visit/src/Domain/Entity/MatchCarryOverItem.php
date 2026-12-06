<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Domain\Entity;

use App\User\Domain\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One manual decision (`confirmed` or `rejected`) of an allocation, kept before a rerun of its import removed it
 * (ADR 050, #2108). Instead of the allocation it holds the carry-over key (`AllocationIdentityKey`: hospital of the
 * carry-over, `case_id_hash`, event fingerprint) and otherwise the columns of the encounter_match row, so the
 * restore can write the same decision for the new allocation with the same key.
 *
 * The encounter and the plausibility snapshot are plain ids without foreign key: if the encounter is gone at the
 * restore, the decision is counted as dropped. Written and read with SQL (MatchCarryOverStore), so the class has
 * no accessors.
 *
 * @psalm-suppress UnusedClass
 * @psalm-suppress UnusedProperty
 */
#[ORM\Entity]
#[ORM\Table(name: 'encounter_match_carry_over_item')]
#[ORM\Index(name: 'idx_encounter_match_carry_over_item_carry_over', fields: ['carryOver'])]
class MatchCarryOverItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * @param array<string, int> $contributions
     */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private MatchCarryOver $carryOver,
        /** md5 hex of AllocationIdentityKey::eventFingerprintSql(). */
        #[ORM\Column(type: Types::STRING, length: 32)]
        private string $eventFingerprint,
        /** The allocation the decision was made on; gone after the rerun, kept for the audit. */
        #[ORM\Column(type: Types::INTEGER)]
        private int $sourceAllocationId,
        #[ORM\Column(type: Types::INTEGER)]
        private int $encounterId,
        #[ORM\Column(type: Types::STRING, length: 16)]
        private string $status,
        #[ORM\Column(type: Types::STRING, length: 16)]
        private string $timeAnchor,
        #[ORM\Column(type: Types::INTEGER)]
        private int $timeDifferenceMinutes,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $decidedAt,
        /** When the matcher first stored the pair. */
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
        #[ORM\Column(type: Types::BINARY, length: 32, nullable: true)]
        private ?string $caseIdHash = null,
        #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
        private bool $conflict = false,
        #[ORM\Column(type: Types::FLOAT, nullable: true)]
        private ?float $score = null,
        #[ORM\Column(type: Types::SMALLINT, nullable: true)]
        private ?int $points = null,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '{}'])]
        private array $contributions = [],
        #[ORM\Column(name: 'pass', type: Types::SMALLINT, nullable: true)]
        private ?int $pass = null,
        #[ORM\Column(type: Types::STRING, length: 16, nullable: true)]
        private ?string $matcherVersion = null,
        #[ORM\Column(type: Types::INTEGER, nullable: true)]
        private ?int $plausibilitySnapshotId = null,
        #[ORM\Column(type: Types::STRING, length: 8, nullable: true)]
        private ?string $plausibilityLevel = null,
        #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
        private bool $plausibilityDecisive = false,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $decidedBy = null,
    ) {
    }
}
