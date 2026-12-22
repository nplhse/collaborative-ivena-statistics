<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure\Obligation;

use App\Plugin\Contract\PluginBundleInterface;
use App\Plugin\Contract\PluginDataTable;
use App\Plugin\Infrastructure\PluginDataTables;
use App\Shared\Application\Plugin\PluginObligationCheckInterface;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The `dataTables()` of every plugin match the database (#2888): the listed tables and columns exist with the foreign
 * keys the list names, a parent has the key column `id` (the removal of a removed plugin joins by it), and every table of the plugin's entities that refers to a hospital, an account, an import or
 * an encounter is listed. A table that refers to none of them is not found.
 */
final readonly class PluginDataTableCheck implements PluginObligationCheckInterface
{
    /** Core tables whose reference makes a plugin table one with hospital or personal data. */
    private const array DATA_TABLES = ['encounter', 'hospital', 'import', 'user'];

    /**
     * @param array<string, class-string> $bundles
     */
    public function __construct(
        private PluginDataTables $dataTables,
        private Connection $connection,
        private EntityManagerInterface $entityManager,
        #[Autowire(param: 'kernel.bundles')]
        private array $bundles,
    ) {
    }

    #[\Override]
    public function problems(): array
    {
        /** @var list<array{table_name: string, column_name: string, referenced_table: string, on_delete: string}> $foreignKeys */
        $foreignKeys = $this->connection->fetchAllAssociative(
            "SELECT src.relname AS table_name, a.attname AS column_name, ref.relname AS referenced_table, c.confdeltype AS on_delete
             FROM pg_constraint c
             JOIN pg_class src ON src.oid = c.conrelid
             JOIN pg_namespace n ON n.oid = src.relnamespace AND n.nspname = current_schema()
             JOIN pg_class ref ON ref.oid = c.confrelid
             JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
             WHERE c.contype = 'f' AND cardinality(c.conkey) = 1",
        );
        /** @var list<array{table_name: string, column_name: string}> $columns */
        $columns = $this->connection->fetchAllAssociative('SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = current_schema()');

        return self::check($this->dataTables->declared(), self::columnsByTable($columns), $foreignKeys, $this->mappedTables());
    }

    /**
     * @param array<string, list<PluginDataTable>>                                                              $declared    by plugin key
     * @param array<string, list<string>>                                                                       $columns     column names by table
     * @param list<array{table_name: string, column_name: string, referenced_table: string, on_delete: string}> $foreignKeys single-column foreign keys; on_delete `c` is CASCADE
     * @param array<string, array<string, string>>                                                              $mapped      plugin key => (entity class => table)
     *
     * @return list<string>
     */
    public static function check(array $declared, array $columns, array $foreignKeys, array $mapped): array
    {
        $references = [];
        foreach ($foreignKeys as $foreignKey) {
            $references[$foreignKey['table_name']][$foreignKey['column_name']] = $foreignKey;
        }

        $problems = [];
        foreach ($declared as $plugin => $tables) {
            $listed = [];
            foreach ($tables as $position => $table) {
                $listed[$table->table] = true;
                if (!isset($columns[$table->table])) {
                    $problems[] = \sprintf('The plugin %s lists the table %s, which does not exist.', $plugin, $table->table);

                    continue;
                }

                $tableReferences = $references[$table->table] ?? [];
                if (null !== $table->hospitalColumn && 'hospital' !== ($tableReferences[$table->hospitalColumn]['referenced_table'] ?? null)) {
                    $problems[] = \sprintf('The plugin %s lists %s.%s as hospital column, but it has no foreign key to hospital.', $plugin, $table->table, $table->hospitalColumn);
                }

                if (null !== $table->parentTable && null !== $table->parentColumn) {
                    $parentReference = $tableReferences[$table->parentColumn] ?? null;
                    if (null === $parentReference || $table->parentTable !== $parentReference['referenced_table'] || 'c' !== $parentReference['on_delete']) {
                        $problems[] = \sprintf('The plugin %s lists %s on %s, but %s.%s has no foreign key with ON DELETE CASCADE to it.', $plugin, $table->table, $table->parentTable, $table->table, $table->parentColumn);
                    }
                    if (!\in_array($table->parentTable, PluginDataTable::CORE_PARENTS, true) && !array_any(\array_slice($tables, $position + 1), static fn (PluginDataTable $later): bool => $later->table === $table->parentTable)) {
                        $problems[] = \sprintf('The plugin %s lists %s on %s, which is neither a core parent nor listed after it.', $plugin, $table->table, $table->parentTable);
                    }
                    if (isset($columns[$table->parentTable]) && !\in_array('id', $columns[$table->parentTable], true)) {
                        $problems[] = \sprintf('The plugin %s lists %s on %s, which has no column id to join it by.', $plugin, $table->table, $table->parentTable);
                    }
                }

                foreach (array_keys($table->personColumns) as $column) {
                    if ('user' !== ($tableReferences[$column]['referenced_table'] ?? null)) {
                        $problems[] = \sprintf('The plugin %s lists %s.%s as person column, but it has no foreign key to user.', $plugin, $table->table, $column);
                    }
                }

                if (null !== $table->auditedEntity && $table->table !== ($mapped[$plugin][$table->auditedEntity] ?? null)) {
                    $problems[] = \sprintf('The plugin %s lists %s as the audited entity of %s, which is no entity of the plugin mapped to that table.', $plugin, $table->auditedEntity, $table->table);
                }
            }

            foreach (array_unique(array_values($mapped[$plugin] ?? [])) as $table) {
                if (isset($listed[$table])) {
                    continue;
                }
                $data = array_values(array_unique(array_intersect(array_column($references[$table] ?? [], 'referenced_table'), self::DATA_TABLES)));
                if ([] !== $data) {
                    sort($data);
                    $problems[] = \sprintf('The table %s of the plugin %s refers to %s, but the plugin\'s dataTables() does not list it.', $table, $plugin, implode(', ', $data));
                }
            }
        }

        return $problems;
    }

    /**
     * @param list<array{table_name: string, column_name: string}> $columns
     *
     * @return array<string, list<string>>
     */
    private static function columnsByTable(array $columns): array
    {
        $byTable = [];
        foreach ($columns as $column) {
            $byTable[$column['table_name']][] = $column['column_name'];
        }

        return $byTable;
    }

    /**
     * @return array<string, array<string, string>> plugin key => (entity class => table) of the entities in the
     *                                              namespace of the plugin bundle
     */
    private function mappedTables(): array
    {
        $namespaces = [];
        foreach ($this->bundles as $class) {
            if (is_a($class, PluginBundleInterface::class, true)) {
                $namespaces[$class::pluginKey()] = substr($class, 0, (int) strrpos($class, '\\') + 1);
            }
        }

        $mapped = [];
        foreach ($this->entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            foreach ($namespaces as $plugin => $namespace) {
                if (str_starts_with($metadata->getName(), $namespace)) {
                    $mapped[$plugin][$metadata->getName()] = $metadata->getTableName();
                }
            }
        }

        return $mapped;
    }
}
