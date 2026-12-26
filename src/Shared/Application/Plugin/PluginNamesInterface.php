<?php

declare(strict_types=1);

namespace App\Shared\Application\Plugin;

/**
 * The names of plugins for users (#3266), for contexts that must not depend on the Plugin context. The Plugin context
 * implements it from the `displayName()` of the plugin bundles.
 */
interface PluginNamesInterface
{
    /**
     * The display name in the current language, or the key when no installed plugin has it: the application does not
     * know the name of a removed plugin.
     */
    public function name(string $pluginKey): string;
}
