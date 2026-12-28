<?php

declare(strict_types=1);

namespace App\Encounter\Contract\Plugin;

use App\Plugin\Contract\PluginBundleInterface;

/**
 * Marks the bundle of a plugin that contributes encounter schemas (ADR 037): a plugin bundle (ADR 057) whose routes
 * the application imports like those of every plugin. The bundle registers its services, Doctrine mapping and
 * migrations path itself.
 */
interface EncounterPluginBundleInterface extends PluginBundleInterface
{
}
