<?php

declare(strict_types=1);

namespace App\Statistics\Application\Contract;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The names of the installed plugins for users (PluginBundleInterface::displayName(), #2845). The Plugin context
 * answers it, so the statistics application layer does not depend on plugin bundles.
 */
interface PluginDisplayNamesInterface
{
    /**
     * Null when no installed plugin has this key.
     */
    public function displayName(string $pluginKey): ?TranslatableInterface;
}
