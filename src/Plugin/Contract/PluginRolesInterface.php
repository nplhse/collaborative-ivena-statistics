<?php

declare(strict_types=1);

namespace App\Plugin\Contract;

/**
 * Optional for a plugin bundle: declares roles of the plugin (#2887). The application offers them in the user
 * administration, names them in the personal data overview and lets ROLE_ADMIN inherit those that ask for it.
 */
interface PluginRolesInterface extends PluginBundleInterface
{
    /**
     * A role name matches `^ROLE_[A-Z][A-Z0-9_]*$` and is no role of the application or of another plugin; otherwise
     * the container is not built. Accounts keep the name when the plugin is removed.
     *
     * @return list<PluginRole>
     */
    public static function roles(): array;
}
