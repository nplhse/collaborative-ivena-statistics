<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only description of the table closure_volume_population_hour (#2867). Observed and expected volume per
 * closure event, population and hour, one column group per metric (ADR 015). The key is the unique index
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
    #[ORM\Column(type: Types::BIGINT)]
    private int|string $eventId;

    #[ORM\Id]
    #[ORM\Column(length: 16)]
    private string $scope;

    #[ORM\Column]
    private int $hospitalId;

    #[ORM\Id]
    #[ORM\Column]
    private int $specialityId;

    #[ORM\Id]
    #[ORM\Column]
    private int $departmentId;

    #[ORM\Id]
    #[ORM\Column]
    private \DateTimeImmutable $bucketStart;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $emergencyBucketEnd = null;

    #[ORM\Column(nullable: true)]
    private ?bool $emergencyInClosure = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $emergencyObservedArea = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $emergencyExpectedArea = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $emergencyObservedHospital = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $emergencyExpectedHospital = null;

    #[ORM\Column(nullable: true)]
    private ?int $emergencyEvaluableSeconds = null;

    #[ORM\Column(nullable: true)]
    private ?int $emergencyBucketSeconds = null;

    #[ORM\Column(nullable: true)]
    private ?int $emergencyReferenceSlotCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $emergencyBlockedSlotCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $emergencyReferenceAssignmentCount = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $emergencyReferenceMode = null;

    #[ORM\Column(nullable: true)]
    private ?bool $emergencyInfluenced = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $emergencyQuality = null;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $emergencyClosureRelevance = null;

    #[ORM\Column(nullable: true)]
    private ?int $emergencyClosedDepartmentCount = null;

    #[ORM\Column(nullable: true)]
    private ?bool $emergencyProvisional = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $emergencyProvisionalReason = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $emergencyReferenceCutoff = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $inpatientBucketEnd = null;

    #[ORM\Column(nullable: true)]
    private ?bool $inpatientInClosure = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $inpatientObservedArea = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $inpatientExpectedArea = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $inpatientObservedHospital = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $inpatientExpectedHospital = null;

    #[ORM\Column(nullable: true)]
    private ?int $inpatientEvaluableSeconds = null;

    #[ORM\Column(nullable: true)]
    private ?int $inpatientBucketSeconds = null;

    #[ORM\Column(nullable: true)]
    private ?int $inpatientReferenceSlotCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $inpatientBlockedSlotCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $inpatientReferenceAssignmentCount = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $inpatientReferenceMode = null;

    #[ORM\Column(nullable: true)]
    private ?bool $inpatientInfluenced = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $inpatientQuality = null;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $inpatientClosureRelevance = null;

    #[ORM\Column(nullable: true)]
    private ?int $inpatientClosedDepartmentCount = null;

    #[ORM\Column(nullable: true)]
    private ?bool $inpatientProvisional = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $inpatientProvisionalReason = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $inpatientReferenceCutoff = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $outpatientBucketEnd = null;

    #[ORM\Column(nullable: true)]
    private ?bool $outpatientInClosure = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $outpatientObservedArea = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $outpatientExpectedArea = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $outpatientObservedHospital = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $outpatientExpectedHospital = null;

    #[ORM\Column(nullable: true)]
    private ?int $outpatientEvaluableSeconds = null;

    #[ORM\Column(nullable: true)]
    private ?int $outpatientBucketSeconds = null;

    #[ORM\Column(nullable: true)]
    private ?int $outpatientReferenceSlotCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $outpatientBlockedSlotCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $outpatientReferenceAssignmentCount = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $outpatientReferenceMode = null;

    #[ORM\Column(nullable: true)]
    private ?bool $outpatientInfluenced = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $outpatientQuality = null;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $outpatientClosureRelevance = null;

    #[ORM\Column(nullable: true)]
    private ?int $outpatientClosedDepartmentCount = null;

    #[ORM\Column(nullable: true)]
    private ?bool $outpatientProvisional = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $outpatientProvisionalReason = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $outpatientReferenceCutoff = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $resusBucketEnd = null;

    #[ORM\Column(nullable: true)]
    private ?bool $resusInClosure = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $resusObservedArea = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $resusExpectedArea = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $resusObservedHospital = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $resusExpectedHospital = null;

    #[ORM\Column(nullable: true)]
    private ?int $resusEvaluableSeconds = null;

    #[ORM\Column(nullable: true)]
    private ?int $resusBucketSeconds = null;

    #[ORM\Column(nullable: true)]
    private ?int $resusReferenceSlotCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $resusBlockedSlotCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $resusReferenceAssignmentCount = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $resusReferenceMode = null;

    #[ORM\Column(nullable: true)]
    private ?bool $resusInfluenced = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $resusQuality = null;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $resusClosureRelevance = null;

    #[ORM\Column(nullable: true)]
    private ?int $resusClosedDepartmentCount = null;

    #[ORM\Column(nullable: true)]
    private ?bool $resusProvisional = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $resusProvisionalReason = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $resusReferenceCutoff = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $cathlabBucketEnd = null;

    #[ORM\Column(nullable: true)]
    private ?bool $cathlabInClosure = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $cathlabObservedArea = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $cathlabExpectedArea = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $cathlabObservedHospital = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $cathlabExpectedHospital = null;

    #[ORM\Column(nullable: true)]
    private ?int $cathlabEvaluableSeconds = null;

    #[ORM\Column(nullable: true)]
    private ?int $cathlabBucketSeconds = null;

    #[ORM\Column(nullable: true)]
    private ?int $cathlabReferenceSlotCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $cathlabBlockedSlotCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $cathlabReferenceAssignmentCount = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $cathlabReferenceMode = null;

    #[ORM\Column(nullable: true)]
    private ?bool $cathlabInfluenced = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $cathlabQuality = null;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $cathlabClosureRelevance = null;

    #[ORM\Column(nullable: true)]
    private ?int $cathlabClosedDepartmentCount = null;

    #[ORM\Column(nullable: true)]
    private ?bool $cathlabProvisional = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $cathlabProvisionalReason = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $cathlabReferenceCutoff = null;
}
