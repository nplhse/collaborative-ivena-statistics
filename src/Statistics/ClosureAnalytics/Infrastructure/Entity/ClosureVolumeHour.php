<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only description of the view closure_volume_hour (#2867). View over closure_volume_population_hour with one
 * row per metric. The key is the key of the table plus the metric; the view itself has none.
 *
 * The closure queries read it with DBAL; this class only describes its columns. It is kept out of the schema diff
 * (doctrine.orm.schema_ignore_classes) and checked against the database by ClosureTableClassesTest.
 *
 * @psalm-suppress MissingConstructor
 * @psalm-suppress UnusedProperty The properties only describe the columns; the closure code uses DBAL (#2867).
 * @psalm-suppress ClassMustBeFinal Not final: Doctrine may generate proxies for entities.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'closure_volume_hour')]
class ClosureVolumeHour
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
    #[ORM\Column(length: 16)]
    private string $metricKind;

    #[ORM\Id]
    #[ORM\Column]
    private \DateTimeImmutable $bucketStart;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $bucketEnd = null;

    #[ORM\Column(nullable: true)]
    private ?bool $inClosure = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $observedArea = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $expectedArea = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $observedHospital = null;

    #[ORM\Column(type: Types::DECIMAL, precision: 14, scale: 4, nullable: true)]
    private ?string $expectedHospital = null;

    #[ORM\Column(nullable: true)]
    private ?int $evaluableSeconds = null;

    #[ORM\Column(nullable: true)]
    private ?int $bucketSeconds = null;

    #[ORM\Column(nullable: true)]
    private ?int $referenceSlotCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $blockedSlotCount = null;

    #[ORM\Column(nullable: true)]
    private ?int $referenceAssignmentCount = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $referenceMode = null;

    #[ORM\Column(nullable: true)]
    private ?bool $influenced = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $quality = null;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $closureRelevance = null;

    #[ORM\Column(nullable: true)]
    private ?int $closedDepartmentCount = null;

    #[ORM\Column(nullable: true)]
    private ?bool $provisional = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $provisionalReason = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $referenceCutoff = null;
}
