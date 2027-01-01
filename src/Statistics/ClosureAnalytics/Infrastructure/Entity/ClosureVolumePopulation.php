<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only description of the table closure_volume_population (#3507). One row per closure event and population,
 * with the values that are equal for all its hours (ADR 015).
 *
 * The closure projections write and read it with DBAL; this class only describes its columns. It is kept out of
 * the schema diff (doctrine.orm.schema_ignore_classes) and checked against the database by ClosureTableClassesTest.
 *
 * @psalm-suppress MissingConstructor
 * @psalm-suppress UnusedProperty The properties only describe the columns; the closure code uses DBAL (#2867).
 * @psalm-suppress ClassMustBeFinal Not final: Doctrine may generate proxies for entities.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'closure_volume_population')]
class ClosureVolumePopulation
{
    #[ORM\Id]
    #[ORM\Column]
    private int $id;

    #[ORM\Column(type: Types::BIGINT)]
    private int|string $eventId;

    #[ORM\Column(length: 16)]
    private string $scope;

    #[ORM\Column]
    private int $hospitalId;

    #[ORM\Column]
    private int $specialityId;

    #[ORM\Column]
    private int $departmentId;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $provisionalReason = null;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $emergencyClosureRelevance = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $emergencyClosedDepartmentCount = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $emergencyReferenceCutoff = null;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $inpatientClosureRelevance = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $inpatientClosedDepartmentCount = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $inpatientReferenceCutoff = null;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $outpatientClosureRelevance = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $outpatientClosedDepartmentCount = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $outpatientReferenceCutoff = null;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $resusClosureRelevance = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $resusClosedDepartmentCount = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $resusReferenceCutoff = null;

    #[ORM\Column(length: 16, nullable: true)]
    private ?string $cathlabClosureRelevance = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $cathlabClosedDepartmentCount = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $cathlabReferenceCutoff = null;
}
