<?php

declare(strict_types=1);

namespace App\Statistics\Contract\FactSource;

use App\Statistics\Contract\StatisticsPolicy;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A table or view of a plugin with at most one row per encounter (ADR 059, "Fact sources and matching"). The core joins
 * it to the allocations through the encounter's assignment; the plugin supplies no SQL. The table must have a primary
 * or unique key on `encounter_id`, or be a view whose construction guarantees one row per encounter. A plugin that can
 * store several records for one encounter picks one with a fixed rule or combines them in such a view.
 *
 * The plugin record marks the fact source whose row means "this encounter has a record of the plugin". The core derives
 * the linkage dimension of the plugin from it (ADR 059, "Missing data and analysed population").
 */
final readonly class EncounterFactSource
{
    /**
     * @param string              $pluginKey  the key of the plugin bundle that supplies the fact source
     * @param string              $key        the statistics key, `<plugin key>.<name>`
     * @param string              $table      the table or view, with the column `encounter_id`
     * @param list<FactDimension> $dimensions
     * @param list<FactMeasure>   $measures
     */
    public function __construct(
        public string $pluginKey,
        public string $key,
        public string $table,
        public TranslatableInterface $label,
        public array $dimensions,
        public array $measures = [],
        public bool $pluginRecord = false,
        public StatisticsPolicy $policy = StatisticsPolicy::OwnHospitals,
    ) {
    }
}
