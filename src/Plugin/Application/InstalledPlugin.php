<?php

declare(strict_types=1);

namespace App\Plugin\Application;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * An installed plugin package as the page "Plugins" and `app:plugin:status` show it (ADR 057).
 */
final readonly class InstalledPlugin
{
    /**
     * @param string|null                                                                   $apiRange   the plugin API range the package requires; null when it
     *                                                                                                  declares none, so its compatibility is unknown
     * @param array<string, array{label: TranslatableInterface, identifiers: list<string>}> $components by provider class
     * @param PluginKey|null                                                                $key        the key of the plugin bundle in the package; null when no
     *                                                                                                  registered plugin bundle lies in it
     */
    public function __construct(
        public string $name,
        public string $version,
        public ?string $apiRange,
        public bool $compatible,
        public MigrationCounts $migrations,
        public array $components,
        public ?PluginKey $key,
    ) {
    }

    /**
     * Every plugin has a plugin bundle (ADR 059): a package without a registered one counts as removed (ADR 057), its
     * routes, services and migrations are not loaded (#2906).
     */
    public function isRegistered(): bool
    {
        return $this->key instanceof PluginKey;
    }
}
