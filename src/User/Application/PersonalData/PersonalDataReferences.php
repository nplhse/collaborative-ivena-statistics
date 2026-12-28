<?php

declare(strict_types=1);

namespace App\User\Application\PersonalData;

use App\Shared\Application\Plugin\PluginDataTablesInterface;

/**
 * Every foreign key to `user` => the kind of record it marks: the core references of PersonalDataCatalog and those the
 * installed plugins declare as person columns of their data tables (ADR 052 amendment of #2464, #2888).
 */
final readonly class PersonalDataReferences
{
    public function __construct(
        private PluginDataTablesInterface $pluginTables,
    ) {
    }

    /**
     * @return array<string, string> `table.column` => kind of record
     *
     * @throws \LogicException when a plugin lists a reference twice or with a kind the catalog does not have
     */
    public function all(): array
    {
        $references = PersonalDataCatalog::REFERENCES;
        foreach ($this->pluginTables->personalDataReferences() as $plugin => $pluginReferences) {
            foreach ($pluginReferences as $reference => $kind) {
                if (isset($references[$reference])) {
                    throw new \LogicException(\sprintf('The plugin %s lists the personal data reference "%s", which is already listed.', $plugin, $reference));
                }
                if (!isset(PersonalDataCatalog::TYPES[$kind])) {
                    throw new \LogicException(\sprintf('The plugin %s lists "%s" as "%s", which is no kind of record of the catalog.', $plugin, $reference, $kind));
                }

                $references[$reference] = $kind;
            }
        }

        return $references;
    }

    /**
     * @return array<string, string> table of a plugin with references => plugin key
     */
    public function pluginTables(): array
    {
        $plugins = [];
        foreach ($this->pluginTables->personalDataReferences() as $plugin => $references) {
            foreach (array_keys($references) as $reference) {
                $plugins[explode('.', $reference, 2)[0]] = $plugin;
            }
        }

        return $plugins;
    }
}
