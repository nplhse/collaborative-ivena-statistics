<?php

declare(strict_types=1);

namespace App\Statistics\Application\Contract;

use App\User\Domain\Entity\User;

/**
 * Whether a user may see aggregated figures of one plugin's encounter data (ADR 059, policy `OwnHospitals`). The
 * Encounter context answers it with its per-plugin grants, so Statistics does not depend on Encounter.
 */
interface PluginAggregateAccessInterface
{
    /**
     * True when the list is not empty and the user may see the plugin's aggregates for every listed hospital.
     *
     * @param list<int> $hospitalIds
     */
    public function canViewAggregates(User $user, string $pluginKey, array $hospitalIds): bool;
}
