<?php

declare(strict_types=1);

namespace App\Encounter\Application\Security;

use App\Allocation\Domain\Entity\Hospital;

/**
 * Subject of an EncounterAttribute check for the data of one plugin (ADR 059, #2900): the hospital and the plugin key
 * (PluginBundleInterface::pluginKey()). The check passes with a grant for all plugins of the hospital or for this
 * plugin. Without plugin key (data whose plugin is unknown, such as an import of a removed plugin) only a grant for
 * all plugins counts. A check with the Hospital alone passes with a grant for any plugin of the hospital; it is meant
 * for data that belongs to no single plugin, such as the base data of an encounter.
 */
final readonly class EncounterGrantSubject
{
    public function __construct(
        public Hospital $hospital,
        public ?string $pluginKey,
    ) {
    }
}
