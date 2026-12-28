<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only description of the table closure_event (#2867). One closure event: the analysis intervals of a hospital
 * grouped by IVENA group id, by exact start and end, or a single interval (closure-architecture.md).
 *
 * The closure projections write and read it with DBAL; this class only describes its columns. It is kept out of
 * the schema diff (doctrine.orm.schema_ignore_classes) and checked against the database by ClosureTableClassesTest.
 *
 * @psalm-suppress MissingConstructor
 * @psalm-suppress UnusedProperty The properties only describe the columns; the closure code uses DBAL (#2867).
 * @psalm-suppress ClassMustBeFinal Not final: Doctrine may generate proxies for entities.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'closure_event')]
class ClosureEvent
{
    #[ORM\Id]
    #[ORM\Column(type: Types::BIGINT)]
    private int|string $id;

    #[ORM\Column]
    private int $hospitalId;

    #[ORM\Column(length: 32)]
    private string $eventType;

    #[ORM\Column(length: 160)]
    private string $groupingKey;

    #[ORM\Column(length: 32, nullable: true)]
    private ?string $sourceGroupId = null;

    #[ORM\Column(length: 64)]
    private string $groupingRule;

    #[ORM\Column]
    private \DateTimeImmutable $startsAt;

    #[ORM\Column]
    private \DateTimeImmutable $endsAt;
}
