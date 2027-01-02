<?php

declare(strict_types=1);

namespace App\Encounter\Infrastructure\Database;

use App\Shared\Application\Database\DbalManagedTablesInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The tables of the ED visit plugin, which the migrations of the application still create (ADR 061). Without the plugin
 * no entity maps them, so a generated migration would drop them; with the plugin its entities map them, and the schema
 * diff has to see them. To be removed with the new migration baseline (#2755), when the plugin alone creates them.
 */
final readonly class EdVisitTables implements DbalManagedTablesInterface
{
    private const string PLUGIN_BUNDLE = 'EdVisitBundle';

    private const array TABLES = [
        'ed_visit',
        'encounter_match',
        'encounter_mts_alias',
        'encounter_mts_diagram',
        'encounter_mts_diagram_indicator',
        'encounter_mts_indicator',
        'encounter_plausibility_area',
        'encounter_plausibility_area_code',
        'encounter_plausibility_area_diagram',
        'encounter_plausibility_cell',
        'encounter_plausibility_snapshot',
        'encounter_plausibility_snapshot_code',
        'encounter_suspected_duplicate',
        'encounter_validation_item',
        'encounter_validation_sample',
    ];

    /**
     * @param array<string, class-string> $bundles by bundle name
     */
    public function __construct(
        #[Autowire(param: 'kernel.bundles')]
        private array $bundles,
    ) {
    }

    #[\Override]
    public function tables(): array
    {
        return isset($this->bundles[self::PLUGIN_BUNDLE]) ? [] : self::TABLES;
    }
}
