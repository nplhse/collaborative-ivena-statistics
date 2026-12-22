<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure;

use App\Plugin\Contract\PluginBundleInterface;
use App\Plugin\Contract\PluginDataTable;
use App\Shared\Application\Plugin\PluginDataTablesInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The `dataTables()` of the registered plugin bundles (#2888).
 */
#[AsAlias(PluginDataTablesInterface::class)]
final readonly class PluginDataTables implements PluginDataTablesInterface
{
    /**
     * @param array<string, class-string> $bundles
     */
    public function __construct(
        #[Autowire(param: 'kernel.bundles')]
        private array $bundles,
    ) {
    }

    /**
     * @return array<string, list<PluginDataTable>> by plugin key
     */
    public function declared(): array
    {
        $declared = [];
        foreach ($this->bundles as $class) {
            if (is_a($class, PluginBundleInterface::class, true)) {
                $declared[$class::pluginKey()] = $class::dataTables();
            }
        }

        return $declared;
    }

    /**
     * @return array<string, list<array<string, mixed>>> normalized data tables by plugin key, as stored with the key
     */
    public function normalized(): array
    {
        return array_map(
            static fn (array $tables): array => array_map(self::normalize(...), $tables),
            $this->declared(),
        );
    }

    #[\Override]
    public function personalDataReferences(): array
    {
        $references = [];
        foreach ($this->declared() as $key => $tables) {
            $references[$key] = [];
            foreach ($tables as $table) {
                foreach ($table->personColumns as $column => $kind) {
                    $references[$key][$table->table.'.'.$column] = $kind;
                }
            }
        }

        return $references;
    }

    /**
     * The form stored with the plugin key, which the application reads without the plugin's code.
     *
     * @return array{table: string, hospital_column: string|null, parent_table: string|null, parent_column: string|null, person_columns: array<string, string>, audited_entity: string|null}
     */
    public static function normalize(PluginDataTable $table): array
    {
        return [
            'table' => $table->table,
            'hospital_column' => $table->hospitalColumn,
            'parent_table' => $table->parentTable,
            'parent_column' => $table->parentColumn,
            'person_columns' => $table->personColumns,
            'audited_entity' => $table->auditedEntity,
        ];
    }
}
