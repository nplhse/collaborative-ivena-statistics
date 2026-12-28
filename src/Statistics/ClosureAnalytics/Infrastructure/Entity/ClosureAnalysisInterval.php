<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only description of the table closure_analysis_interval (#2867). One analysis interval per matching key:
 * hospital, speciality, department, bounds, reason, facility kind, closure unit and IVENA group id, assigned to a
 * closure event.
 *
 * The closure projections write and read it with DBAL; this class only describes its columns. It is kept out of
 * the schema diff (doctrine.orm.schema_ignore_classes) and checked against the database by ClosureTableClassesTest.
 *
 * @psalm-suppress MissingConstructor
 * @psalm-suppress UnusedProperty The properties only describe the columns; the closure code uses DBAL (#2867).
 * @psalm-suppress ClassMustBeFinal Not final: Doctrine may generate proxies for entities.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'closure_analysis_interval')]
class ClosureAnalysisInterval
{
    #[ORM\Id]
    #[ORM\Column]
    private int $id;

    #[ORM\Column(type: Types::BIGINT)]
    private int|string $eventId;

    #[ORM\Column]
    private int $hospitalId;

    #[ORM\Column]
    private int $specialityId;

    #[ORM\Column]
    private int $departmentId;

    #[ORM\Column]
    private \DateTimeImmutable $startsAt;

    #[ORM\Column]
    private \DateTimeImmutable $endsAt;

    #[ORM\Column(length: 64)]
    private string $reason;

    #[ORM\Column(length: 32)]
    private string $facilityKind;

    #[ORM\Column(nullable: true)]
    private ?string $closureUnit = null;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $sourceGroupId = null;

    #[ORM\Column(length: 64)]
    private string $fingerprint;
}
