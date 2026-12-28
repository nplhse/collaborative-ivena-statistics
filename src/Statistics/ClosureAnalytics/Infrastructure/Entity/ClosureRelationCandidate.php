<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only description of the table closure_relation_candidate (#2867). Marks two overlapping or adjacent analysis
 * intervals of the same department that belong to different events.
 *
 * The closure projections write and read it with DBAL; this class only describes its columns. It is kept out of
 * the schema diff (doctrine.orm.schema_ignore_classes) and checked against the database by ClosureTableClassesTest.
 *
 * @psalm-suppress MissingConstructor
 * @psalm-suppress UnusedProperty The properties only describe the columns; the closure code uses DBAL (#2867).
 * @psalm-suppress ClassMustBeFinal Not final: Doctrine may generate proxies for entities.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'closure_relation_candidate')]
class ClosureRelationCandidate
{
    #[ORM\Id]
    #[ORM\Column(type: Types::BIGINT)]
    private int|string $id;

    #[ORM\Column]
    private int $hospitalId;

    #[ORM\Column]
    private int $analysisIntervalLowId;

    #[ORM\Column]
    private int $analysisIntervalHighId;

    #[ORM\Column(length: 32)]
    private string $kind;
}
