<?php

declare(strict_types=1);

namespace App\Shared\Application\Plugin;

/**
 * Plugins that were removed with their data kept (ADR 057, "Removal of a plugin", #2873), for contexts that must not
 * depend on the Plugin context. The Plugin context implements it.
 */
interface RemovedPluginsInterface
{
    /**
     * @return list<string> migration namespaces of the removed plugins, sorted; empty when no plugin is removed
     */
    public function namespaces(): array;
}
