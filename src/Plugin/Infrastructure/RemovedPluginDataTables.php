<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure;

use App\Plugin\Contract\PersonalDataKind;
use App\Plugin\Contract\PluginBundleInterface;
use App\Plugin\Contract\PluginDataTable;
use App\Plugin\Infrastructure\Repository\RegisteredPluginRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The stored data tables of the plugins that were removed with their data kept (#2888): a recorded plugin key that
 * no registered bundle declares any more. Only tables that still exist count, so a table dropped by hand is left out.
 */
final readonly class RemovedPluginDataTables
{
    /**
     * @param array<string, class-string> $bundles
     */
    public function __construct(
        #[Autowire(param: 'kernel.bundles')]
        private array $bundles,
        private RegisteredPluginRepository $registeredPlugins,
        private Connection $connection,
    ) {
    }

    /**
     * @return array<string, list<PluginDataTable>> by plugin key, in the stored order
     */
    public function all(): array
    {
        $installed = [];
        foreach ($this->bundles as $class) {
            if (is_a($class, PluginBundleInterface::class, true)) {
                $installed[$class::pluginKey()] = true;
            }
        }

        $removed = [];
        foreach ($this->registeredPlugins->dataTablesByKey() as $key => $stored) {
            if (!isset($installed[$key]) && [] !== $stored) {
                $removed[$key] = array_values(array_filter(array_map(self::denormalize(...), $stored)));
            }
        }

        $names = array_values(array_unique(array_merge(...array_values(array_map(
            static fn (array $tables): array => array_map(static fn (PluginDataTable $table): string => $table->table, $tables),
            $removed,
        )))));
        if ([] === $names) {
            return [];
        }

        /** @var list<string> $existing */
        $existing = $this->connection->fetchFirstColumn(
            'SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = current_schema() WHERE c.relkind IN (\'r\', \'p\') AND c.relname IN (:names)',
            ['names' => $names],
            ['names' => ArrayParameterType::STRING],
        );

        return array_filter(array_map(
            static fn (array $tables): array => array_values(array_filter($tables, static fn (PluginDataTable $table): bool => \in_array($table->table, $existing, true))),
            $removed,
        ));
    }

    /**
     * The stored form of PluginDataTables::normalize() as a table again; null for an entry that is not one.
     *
     * @param array<string, mixed> $stored
     */
    public static function denormalize(array $stored): ?PluginDataTable
    {
        $table = $stored['table'] ?? null;
        $personColumns = $stored['person_columns'] ?? [];
        $auditedEntity = $stored['audited_entity'] ?? null;
        if (!\is_string($table) || !\is_array($personColumns) || (null !== $auditedEntity && !\is_string($auditedEntity))) {
            return null;
        }
        $personColumns = array_map(
            PersonalDataKind::from(...),
            array_filter($personColumns, static fn (mixed $kind, int|string $column): bool => \is_string($kind) && \is_string($column), \ARRAY_FILTER_USE_BOTH),
        );

        $hospitalColumn = $stored['hospital_column'] ?? null;
        if (\is_string($hospitalColumn)) {
            return PluginDataTable::withHospital($table, $hospitalColumn, $personColumns, $auditedEntity);
        }

        $parentTable = $stored['parent_table'] ?? null;
        $parentColumn = $stored['parent_column'] ?? null;
        if (\is_string($parentTable) && \is_string($parentColumn)) {
            return PluginDataTable::onParent($table, $parentTable, $parentColumn, $personColumns, $auditedEntity);
        }

        return null;
    }
}
