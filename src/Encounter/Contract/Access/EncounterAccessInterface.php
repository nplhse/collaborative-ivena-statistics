<?php

declare(strict_types=1);

namespace App\Encounter\Contract\Access;

/**
 * Access to case data for pages of encounter schema plugins (ADR 037), so that a plugin needs neither the
 * Hospital entity nor the Encounter voter. Same rule as EncounterAttribute::VIEW_CASES with EncounterGrantSubject:
 * beta role and the grant action VIEW_CASES (or REVIEW) for the hospital in a grant for all plugins or for the
 * plugin, or ROLE_ADMIN (ADR 059, #2900). A plugin passes its own key (PluginBundleInterface::pluginKey()).
 */
interface EncounterAccessInterface
{
    /**
     * Whether the current user may view the plugin's case data of the hospital; false for an unknown hospital.
     */
    public function canViewCases(int $hospitalId, string $pluginKey): bool;

    /**
     * Hospitals with encounter data whose cases of the plugin the current user may view, by name.
     *
     * @return list<array{id: int, name: string}>
     */
    public function hospitalsWithViewCases(string $pluginKey): array;
}
