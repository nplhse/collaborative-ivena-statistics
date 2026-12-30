<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only description of the table closure_volume_population_hour (#2867, #3507). Counters per population and hour,
 * one column group per metric; the flag columns hold one bit per metric (ADR 015). The key is the unique index
 * uniq_closure_volume_population_hour_grain.
 *
 * The closure projections write and read it with DBAL; this class only describes its columns. It is kept out of
 * the schema diff (doctrine.orm.schema_ignore_classes) and checked against the database by ClosureTableClassesTest.
 *
 * @psalm-suppress MissingConstructor
 * @psalm-suppress UnusedProperty The properties only describe the columns; the closure code uses DBAL (#2867).
 * @psalm-suppress ClassMustBeFinal Not final: Doctrine may generate proxies for entities.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'closure_volume_population_hour')]
class ClosureVolumePopulationHour
{
    #[ORM\Id]
    #[ORM\Column]
    private int $populationId;

    #[ORM\Id]
    #[ORM\Column(type: Types::SMALLINT)]
    private int $wallSeconds;

    #[ORM\Id]
    #[ORM\Column(type: Types::SMALLINT)]
    private int $bucketSeconds;

    #[ORM\Id]
    #[ORM\Column]
    private \DateTimeImmutable $bucketStart;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $inClosure;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $influenced;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $weekdayReference;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $dayTimeReference;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $emergencyObservedArea = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $emergencyObservedHospital = null;

    #[ORM\Column(nullable: true)]
    private ?int $emergencyExpectedHospital = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $emergencyReferenceAssignmentCount = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $emergencyReferenceSlotCount = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $emergencyBlockedSlotCount = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $inpatientObservedArea = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $inpatientObservedHospital = null;

    #[ORM\Column(nullable: true)]
    private ?int $inpatientExpectedHospital = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $inpatientReferenceAssignmentCount = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $inpatientReferenceSlotCount = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $inpatientBlockedSlotCount = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $outpatientObservedArea = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $outpatientObservedHospital = null;

    #[ORM\Column(nullable: true)]
    private ?int $outpatientExpectedHospital = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $outpatientReferenceAssignmentCount = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $outpatientReferenceSlotCount = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $outpatientBlockedSlotCount = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $resusObservedArea = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $resusObservedHospital = null;

    #[ORM\Column(nullable: true)]
    private ?int $resusExpectedHospital = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $resusReferenceAssignmentCount = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $resusReferenceSlotCount = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $resusBlockedSlotCount = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $cathlabObservedArea = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $cathlabObservedHospital = null;

    #[ORM\Column(nullable: true)]
    private ?int $cathlabExpectedHospital = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $cathlabReferenceAssignmentCount = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $cathlabReferenceSlotCount = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $cathlabBlockedSlotCount = null;
}
