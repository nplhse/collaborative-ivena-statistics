<?php

declare(strict_types=1);

namespace App\Plugin\Contract;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * A role a plugin declares for its own pages (#2887). An administrator assigns it to a user like a role of the
 * application.
 */
final readonly class PluginRole
{
    /**
     * @param string                $name             the permanent role name, for example `ROLE_EXAMPLE_REVIEWER`;
     *                                                the user accounts store it
     * @param TranslatableInterface $label            the name shown to users, a message in the plugin's own translation domain
     * @param bool                  $inheritedByAdmin whether every administrator has the role without an assignment
     */
    public function __construct(
        public string $name,
        public TranslatableInterface $label,
        public bool $inheritedByAdmin = false,
    ) {
    }
}
