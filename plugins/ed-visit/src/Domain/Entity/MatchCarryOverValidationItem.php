<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Domain\Entity;

use App\User\Domain\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One match validation item of an allocation (with or without verdict), kept before a rerun of its import removed
 * it by cascade (ADR 050, #2108). Holds the allocation's carry-over key instead of the allocation and otherwise the
 * columns of `encounter_validation_item`, so the restore can write the same item for the new allocation with the
 * same key, in the same sample and position.
 *
 * Sample, visit, replacement visit and plausibility snapshot are plain ids without foreign key: what is gone at the
 * restore drops the item (sample, visit) or its reference (replacement visit, as `ON DELETE SET NULL` would).
 * Written and read with SQL (MatchCarryOverStore), so the class has no accessors.
 *
 * @psalm-suppress UnusedClass
 * @psalm-suppress UnusedProperty
 */
#[ORM\Entity]
#[ORM\Table(name: 'encounter_match_carry_over_validation_item')]
#[ORM\Index(name: 'idx_encounter_match_carry_over_validation_item_carry_over', fields: ['carryOver'])]
class MatchCarryOverValidationItem
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private MatchCarryOver $carryOver,
        /** md5 hex of AllocationIdentityKey::eventFingerprintSql(). */
        #[ORM\Column(type: Types::STRING, length: 32)]
        private string $eventFingerprint,
        /** The item and the allocation it was drawn for; both gone after the rerun, kept for the audit. */
        #[ORM\Column(type: Types::INTEGER)]
        private int $sourceItemId,
        #[ORM\Column(type: Types::INTEGER)]
        private int $sourceAllocationId,
        #[ORM\Column(type: Types::INTEGER)]
        private int $sampleId,
        #[ORM\Column(type: Types::SMALLINT)]
        private int $position,
        #[ORM\Column(type: Types::STRING, length: 24)]
        private string $stratum,
        #[ORM\Column(type: Types::BINARY, length: 32, nullable: true)]
        private ?string $caseIdHash = null,
        #[ORM\Column(type: Types::STRING, length: 16, nullable: true)]
        private ?string $band = null,
        #[ORM\Column(type: Types::INTEGER, nullable: true)]
        private ?int $encounterId = null,
        #[ORM\Column(type: Types::STRING, length: 16, nullable: true)]
        private ?string $sampledStatus = null,
        #[ORM\Column(type: Types::FLOAT, nullable: true)]
        private ?float $score = null,
        #[ORM\Column(type: Types::SMALLINT, nullable: true)]
        private ?int $points = null,
        #[ORM\Column(name: 'pass', type: Types::SMALLINT, nullable: true)]
        private ?int $pass = null,
        #[ORM\Column(type: Types::STRING, length: 16, nullable: true)]
        private ?string $matcherVersion = null,
        #[ORM\Column(type: Types::INTEGER, nullable: true)]
        private ?int $plausibilitySnapshotId = null,
        #[ORM\Column(type: Types::BOOLEAN, nullable: true)]
        private ?bool $plausibilityDecisive = null,
        #[ORM\Column(type: Types::STRING, length: 16, nullable: true)]
        private ?string $verdict = null,
        #[ORM\Column(type: Types::INTEGER, nullable: true)]
        private ?int $replacementEncounterId = null,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
        private ?User $decidedBy = null,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $decidedAt = null,
    ) {
    }
}
