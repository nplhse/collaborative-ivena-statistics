<?php

declare(strict_types=1);

namespace App\Shared\Application\Plugin;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * A rule every installed plugin must keep, checked by `app:plugin:status` in each installation (#2893), not only by
 * the core tests. A context that sets the rule implements it, and the plugin context collects the checks. It lies in
 * Shared like `RemovedPluginsInterface` (#2873), so no context depends on another for it.
 * Not part of the plugin API: only the application implements it.
 */
#[AutoconfigureTag(self::TAG)]
interface PluginObligationCheckInterface
{
    public const string TAG = 'app.plugin_obligation_check';

    /**
     * @return list<string> one sentence for each broken rule; none when every plugin keeps it
     */
    public function problems(): array;
}
