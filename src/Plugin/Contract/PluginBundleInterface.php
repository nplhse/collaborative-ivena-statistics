<?php

declare(strict_types=1);

namespace App\Plugin\Contract;

use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Marks the Symfony bundle of a plugin (ADR 057). The application imports the bundle's `config/routes.php` (if it has
 * one), so enabling the bundle in `config/bundles.php` needs no route file in the application. The bundle registers
 * its services, Doctrine mapping and migrations path itself. What a plugin adds follows from the extension points it
 * implements; an encounter schema plugin also implements EncounterPluginBundleInterface.
 */
interface PluginBundleInterface
{
    /**
     * The permanent key of the plugin (ADR 059, "Plugin keys are permanent and unique"), for example `ed_visit`.
     * Permissions per plugin, the plugin's statistics keys (prefix `<key>.`) and saved analyses depend on it.
     *
     * The key matches `^[a-z][a-z0-9_]{1,31}$`, is not `app`, `core` or `all`, and never changes. The application
     * records it with the plugin's Composer package and refuses another package with the same key, also after the
     * plugin was removed.
     */
    public static function pluginKey(): string;

    /**
     * The plugin's tables with hospital or personal data, in the order they are deleted: a table before its parent
     * (#2888). A plugin without such tables returns an empty list. `app:plugin:status --strict` checks the list
     * against the database, and every deploy stores it with the plugin key.
     *
     * @return list<PluginDataTable>
     */
    public static function dataTables(): array;

    /**
     * The name of the plugin shown to users (#2845), for example "ED visits (MTS)": in the encounter grants and as the
     * group of the plugin's dimensions and measures in the Analysis Explorer. A message in the plugin's own
     * translation domain.
     */
    public static function displayName(): TranslatableInterface;
}
