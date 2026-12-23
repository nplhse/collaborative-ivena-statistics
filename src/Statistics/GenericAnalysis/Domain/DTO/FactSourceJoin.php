<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Domain\DTO;

/**
 * The encounter fact source a plugin dimension reads (ADR 059): the core joins it as
 * `allocation → encounter (allocation_id, same hospital) → table (encounter_id)` under the alias.
 */
final readonly class FactSourceJoin
{
    public function __construct(
        public string $pluginKey,
        public string $table,
        public string $alias,
    ) {
    }
}
