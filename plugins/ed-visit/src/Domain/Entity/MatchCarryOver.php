<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Domain\Entity;

use App\Allocation\Domain\Entity\Hospital;
use App\Import\Domain\Entity\Import;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The carry-over of match decisions for one allocation import (ADR 050, #2108): while pending, the decisions
 * kept before its rerun (MatchCarryOverItem) wait for its next successful run; after the restore, the report
 * of that restore. For an `ed_visit` import, the report of its last reprocess: replaced visits, confirmed links
 * offered again as proposals (`restored`), dropped decisions and ambiguous visits (written at once, never pending).
 *
 * One row per import. A rerun before the restore adds to the pending items; a rerun after it starts a new
 * carry-over in the same row. Goes with its import (deletion keeps today's behaviour) and with its hospital.
 * Written and read with SQL (MatchCarryOverStore, MatchCarryOverReportQuery), so the class has no accessors.
 *
 * @psalm-suppress UnusedClass
 * @psalm-suppress UnusedProperty
 */
#[ORM\Entity]
#[ORM\Table(name: 'encounter_match_carry_over')]
#[ORM\UniqueConstraint(name: 'uniq_encounter_match_carry_over_import', fields: ['import'])]
class MatchCarryOver
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /**
     * @param list<string> $days arrival days (Y-m-d) of the allocations the rerun removed, for the matcher run after
     *                           the restore
     */
    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Import $import,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Hospital $hospital,
        /** When the first rerun of this carry-over kept its decisions. */
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $preparedAt,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '[]'])]
        private array $days = [],
        /** Null while pending. */
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $restoredAt = null,
        #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
        private int $restored = 0,
        #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
        private int $dropped = 0,
        #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
        private int $ambiguous = 0,
        /** Match validation items (with or without verdict), counted apart from the link decisions. */
        #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
        private int $validationRestored = 0,
        #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
        private int $validationDropped = 0,
        #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
        private int $validationAmbiguous = 0,
        /** `ed_visit` import: visits whose fingerprint changed that took over their old encounter (E5). */
        #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
        private int $replacedVisits = 0,
    ) {
    }
}
