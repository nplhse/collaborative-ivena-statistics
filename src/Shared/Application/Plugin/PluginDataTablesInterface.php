<?php

declare(strict_types=1);

namespace App\Shared\Application\Plugin;

/**
 * The tables of the plugins with hospital or personal data (#2888), for contexts that must not depend on the Plugin
 * context. The Plugin context implements it from the `dataTables()` of the plugin bundles.
 */
interface PluginDataTablesInterface
{
    /**
     * The person columns of the installed plugins and of the plugins removed with their data kept, whose tables still
     * exist.
     *
     * @return array<string, array<string, string>> plugin key => (`table.column` of a foreign key to `user` => kind of
     *                                              record of the personal data catalog)
     */
    public function personalDataReferences(): array;
}
