<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only description of the table closure_analysis_care_level (#2867). The set of care levels of an analysis
 * interval.
 *
 * The closure projections write and read it with DBAL; this class only describes its columns. It is kept out of
 * the schema diff (doctrine.orm.schema_ignore_classes) and checked against the database by ClosureTableClassesTest.
 *
 * @psalm-suppress MissingConstructor
 * @psalm-suppress UnusedProperty The properties only describe the columns; the closure code uses DBAL (#2867).
 * @psalm-suppress ClassMustBeFinal Not final: Doctrine may generate proxies for entities.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'closure_analysis_care_level')]
class ClosureAnalysisCareLevel
{
    #[ORM\Id]
    #[ORM\Column]
    private int $analysisIntervalId;

    #[ORM\Id]
    #[ORM\Column(length: 32)]
    private string $careLevel;
}
