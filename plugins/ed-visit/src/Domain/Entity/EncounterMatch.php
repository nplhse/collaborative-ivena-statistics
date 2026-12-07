<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Domain\Entity;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Entity\Encounter;
use App\Encounter\Domain\Enum\AnchorSource;
use App\Shared\Infrastructure\Audit\Attribute as Audit;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Domain\Enum\MatchStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One pair of ED visit and IVENA allocation with its matching result or manual decision (ADR 030, #1053).
 *
 * The row keeps how the pair was scored: score (agreement 0.0–1.0, not a probability), points per
 * feature, the pass, the matcher version, the time anchor used (ED admission, or the first assessment
 * contact as marked substitute) and the time difference. Since matcher 1.2.0 a pair of pass 2 also keeps the
 * plausibility snapshot and cell level of its bonus and whether the bonus was decisive (ADR 030 amendment, ADR 033);
 * analyses comparing PZC with the MTS diagram leave out or separate decisive pairs. Automatic rows are written by the matcher
 * (`EncounterMatchRepository`), manual decisions by the review (#1054).
 *
 * Deletion: the row goes with its visit (ON DELETE CASCADE from `encounter`: import deletion, reprocess,
 * key change "delete") and with its allocation (ON DELETE CASCADE from `allocation`: deletion or
 * reprocess of the allocation import; a reprocess keeps the manual decisions first, MatchCarryOverItem).
 * Effective links are one-to-one (partial unique indexes); one row per pair.
 *
 * Audited: manual decisions go through the entity under the review's audit intents
 * (`encounter.match.decided`, `encounter.match.swapped`), and so do decisions carried over to the new allocations
 * of a reprocessed import (`encounter.match.carried_over`, ADR 050); the matcher's rows are written without the ORM.
 *
 * The partial index conditions are written in the form PostgreSQL stores them (pg_get_expr), so the schema diff
 * stays empty (#1398).
 */
#[ORM\Entity]
#[Audit\Audited]
#[ORM\Table(name: 'encounter_match')]
#[ORM\UniqueConstraint(name: 'uniq_encounter_match_pair', fields: ['allocation', 'encounter'])]
#[ORM\UniqueConstraint(name: 'uniq_encounter_match_effective_allocation', fields: ['allocation'], options: ['where' => "((status)::text = ANY (ARRAY[('auto_accepted'::character varying)::text, ('confirmed'::character varying)::text]))"])]
#[ORM\UniqueConstraint(name: 'uniq_encounter_match_effective_encounter', fields: ['encounter'], options: ['where' => "((status)::text = ANY (ARRAY[('auto_accepted'::character varying)::text, ('confirmed'::character varying)::text]))"])]
#[ORM\Index(name: 'idx_encounter_match_encounter', fields: ['encounter'])]
#[ORM\Index(name: 'idx_encounter_match_hospital_status', fields: ['hospital', 'status'])]
class EncounterMatch
{
    /** Keys of the matcher features, see MatchFeature. */
    private const array FEATURE_ORDER = ['time', 'sex', 'age', 'arrival_route', 'physician', 'work_accident', 'plausibility'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Hospital $hospital;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Allocation $allocation;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Encounter $encounter;

    #[ORM\Column(type: Types::STRING, length: 16, enumType: MatchStatus::class)]
    private MatchStatus $status;

    /** Set when two or more allocations reached the auto-accept threshold for this visit in the same pass. */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $conflict;

    /** Agreement 0.0–1.0 among the allocation's candidates and the "no match" option; null for a manual pair without matcher result. */
    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    private ?float $score;

    /** Sum of the feature points. */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $points;

    /** @var array<string, int> points per feature */
    #[ORM\Column(type: Types::JSON, options: ['jsonb' => true, 'default' => '{}'])]
    private array $contributions;

    #[ORM\Column(name: 'pass', type: Types::SMALLINT, nullable: true)]
    private ?int $pass;

    #[ORM\Column(type: Types::STRING, length: 16, nullable: true)]
    private ?string $matcherVersion;

    /** Matching anchor: ED admission, or the first assessment contact as marked substitute. */
    #[ORM\Column(type: Types::STRING, length: 16, enumType: AnchorSource::class)]
    private AnchorSource $timeAnchor;

    /** Matching anchor minus IVENA arrival, in minutes. */
    #[ORM\Column(type: Types::INTEGER)]
    private int $timeDifferenceMinutes;

    /**
     * Snapshot of the plausibility table the bonus was read from (matcher 1.2.0, pass 2); null otherwise. Active and
     * retired snapshots are never deleted (ADR 033), so the reference restricts deletion.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?PlausibilitySnapshot $plausibilitySnapshot;

    /** Cell level of the bonus (`exact`, `area`, `none`); null when no bonus was looked up. */
    #[ORM\Column(type: Types::STRING, length: 8, nullable: true)]
    private ?string $plausibilityLevel;

    /** The pair would not have reached its automatic status without the bonus (ADR 030 amendment). */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $plausibilityDecisive;

    /**
     * A proposal that was a confirmed link of a visit whose fingerprint changed on a reprocess (ADR 050): kept by
     * matcher runs and reserving both sides until a person decides; `decided_by`/`decided_at` keep the earlier
     * confirmation as provenance.
     */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $previouslyConfirmed = false;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $decidedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /**
     * @param array<string, int> $contributions
     */
    public function __construct(
        Allocation $allocation,
        Encounter $encounter,
        MatchStatus $status,
        AnchorSource $timeAnchor,
        int $timeDifferenceMinutes,
        \DateTimeImmutable $createdAt,
        ?float $score = null,
        ?int $points = null,
        array $contributions = [],
        ?int $pass = null,
        ?string $matcherVersion = null,
        bool $conflict = false,
        ?PlausibilitySnapshot $plausibilitySnapshot = null,
        ?string $plausibilityLevel = null,
        bool $plausibilityDecisive = false,
    ) {
        $allocationHospital = $allocation->getHospital();
        $allocationHospitalId = $allocationHospital?->getId();
        $sameHospital = $allocationHospital === $encounter->getHospital()
            || (null !== $allocationHospitalId && $allocationHospitalId === $encounter->getHospital()->getId());
        if (!$sameHospital) {
            throw new \InvalidArgumentException('Visit and allocation must belong to the same hospital.');
        }

        if ($status->isManual()) {
            throw new \InvalidArgumentException('A pair starts as automatic link or proposal; record a decision with decide().');
        }

        if (null !== $score && ($score < 0.0 || $score > 1.0)) {
            throw new \InvalidArgumentException(sprintf('The score lies between 0 and 1, got %s.', $score));
        }

        $this->hospital = $encounter->getHospital();
        $this->allocation = $allocation;
        $this->encounter = $encounter;
        $this->status = $status;
        $this->timeAnchor = $timeAnchor;
        $this->timeDifferenceMinutes = $timeDifferenceMinutes;
        $this->createdAt = $createdAt;
        $this->score = $score;
        $this->points = $points;
        $this->contributions = $contributions;
        $this->pass = $pass;
        $this->matcherVersion = $matcherVersion;
        $this->conflict = $conflict;
        $this->plausibilitySnapshot = $plausibilitySnapshot;
        $this->plausibilityLevel = $plausibilityLevel;
        $this->plausibilityDecisive = $plausibilityDecisive;
    }

    /**
     * Records a manual decision (confirm or reject); no matcher run changes it afterwards.
     *
     * @psalm-api Used by the match review (#1054).
     */
    public function decide(MatchStatus $decision, User $decidedBy, \DateTimeImmutable $decidedAt): void
    {
        if (!$decision->isManual()) {
            throw new \InvalidArgumentException('Only "confirmed" and "rejected" are decisions.');
        }

        $this->status = $decision;
        $this->previouslyConfirmed = false;
        $this->decidedBy = $decidedBy;
        $this->decidedAt = $decidedAt;
    }

    /**
     * Writes a decision kept before a rerun of the allocation's import onto the new allocation (ADR 050), with the
     * person and time of the original decision. The person may be gone (`decided_by` was set to null).
     */
    public function carryOverDecision(MatchStatus $decision, ?User $decidedBy, \DateTimeImmutable $decidedAt): void
    {
        if (!$decision->isManual()) {
            throw new \InvalidArgumentException('Only "confirmed" and "rejected" are decisions.');
        }

        $this->status = $decision;
        $this->decidedBy = $decidedBy;
        $this->decidedAt = $decidedAt;
    }

    /**
     * Turns a confirmed link into a proposal marked "previously confirmed" (ADR 050): the visit's time anchor changed,
     * so the confirmation is offered again instead of staying effective. Who confirmed it and when stay as provenance.
     */
    public function reopenAsPreviouslyConfirmed(): void
    {
        if (MatchStatus::Confirmed !== $this->status) {
            throw new \LogicException('Only a confirmed link is reopened.');
        }

        $this->status = MatchStatus::Proposed;
        $this->previouslyConfirmed = true;
    }

    public function isPreviouslyConfirmed(): bool
    {
        return $this->previouslyConfirmed;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getHospital(): Hospital
    {
        return $this->hospital;
    }

    public function getAllocation(): Allocation
    {
        return $this->allocation;
    }

    public function getEncounter(): Encounter
    {
        return $this->encounter;
    }

    public function getStatus(): MatchStatus
    {
        return $this->status;
    }

    public function isConflict(): bool
    {
        return $this->conflict;
    }

    public function getScore(): ?float
    {
        return $this->score;
    }

    public function getPoints(): ?int
    {
        return $this->points;
    }

    /**
     * Points per feature in the order they were scored (JSONB does not keep the key order).
     *
     * @return array<string, int>
     */
    public function getContributions(): array
    {
        $ordered = [];
        foreach (self::FEATURE_ORDER as $feature) {
            if (\array_key_exists($feature, $this->contributions)) {
                $ordered[$feature] = $this->contributions[$feature];
            }
        }

        return $ordered + $this->contributions;
    }

    public function getPass(): ?int
    {
        return $this->pass;
    }

    public function getMatcherVersion(): ?string
    {
        return $this->matcherVersion;
    }

    public function getPlausibilitySnapshot(): ?PlausibilitySnapshot
    {
        return $this->plausibilitySnapshot;
    }

    public function getPlausibilityLevel(): ?string
    {
        return $this->plausibilityLevel;
    }

    public function isPlausibilityDecisive(): bool
    {
        return $this->plausibilityDecisive;
    }

    public function getTimeAnchor(): AnchorSource
    {
        return $this->timeAnchor;
    }

    public function getTimeDifferenceMinutes(): int
    {
        return $this->timeDifferenceMinutes;
    }

    public function getDecidedBy(): ?User
    {
        return $this->decidedBy;
    }

    public function getDecidedAt(): ?\DateTimeImmutable
    {
        return $this->decidedAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
