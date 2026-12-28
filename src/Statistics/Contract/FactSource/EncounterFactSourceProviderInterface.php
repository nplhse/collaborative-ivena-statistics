<?php

declare(strict_types=1);

namespace App\Statistics\Contract\FactSource;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Supplies the encounter fact sources of a plugin (ADR 059). The method is static, so the core validates the
 * definitions when the container is built; an invalid definition stops the build with a message that names the plugin,
 * the definition and the problem.
 */
#[AutoconfigureTag(self::TAG)]
interface EncounterFactSourceProviderInterface
{
    public const string TAG = 'app.statistics.encounter_fact_source_provider';

    /**
     * @return list<EncounterFactSource>
     */
    public static function factSources(): array;
}
