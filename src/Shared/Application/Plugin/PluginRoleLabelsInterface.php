<?php

declare(strict_types=1);

namespace App\Shared\Application\Plugin;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The roles the installed plugins declare (#2887), for contexts that must not depend on the Plugin context. The Plugin
 * context implements it from the `roles()` of the plugin bundles.
 */
interface PluginRoleLabelsInterface
{
    /**
     * @return array<string, TranslatableInterface> label by role name
     */
    public function labels(): array;
}
