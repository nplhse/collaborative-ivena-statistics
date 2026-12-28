<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure\HospitalDataRemoval;

use App\Plugin\Contract\PluginDataTable;
use App\Plugin\Infrastructure\RemovedPluginDataTables;
use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Removes the data of a hospital in the tables of plugins that were removed with their data kept, from the stored data
 * tables (#2888, ADR 052 section 9). An installed plugin removes its data itself (EncounterHospitalDataRemoverInterface).
 *
 * Runs before the encounters and imports (priority 300), because a plugin table may refer to them without a cascade.
 * Each table is emptied in its stored order, child tables before their parents, in batches of BATCH_SIZE rows, each
 * statement on its own. A table without a hospital column is reached through its parents, whose key is `id`.
 */
#[AsTaggedItem(priority: 300)]
final readonly class RemovedPluginHospitalDataParticipant implements HospitalDataRemovalParticipantInterface
{
    public const int BATCH_SIZE = 10_000;

    public function __construct(
        private RemovedPluginDataTables $removedPlugins,
        private Connection $connection,
        private AuditPersonalValueEraser $auditEraser,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'removed_plugins';
    }

    #[\Override]
    public function label(): TranslatableInterface
    {
        return new TranslatableMessage('hospital_data_removal.step.removed_plugins', [], 'allocation');
    }

    #[\Override]
    public function countForHospital(int $hospitalId): array
    {
        $counts = [];
        foreach ($this->selections() as $item => $selection) {
            $counts[$item] = (int) $this->connection->fetchOne('SELECT COUNT(*) '.$selection['from'], ['hospital' => $hospitalId]);
        }

        return $counts;
    }

    #[\Override]
    public function removeForHospital(int $hospitalId): array
    {
        $removed = [];
        foreach ($this->selections() as $item => $selection) {
            if (null !== $selection['auditedEntity']) {
                $this->auditEraser->clearChangesOfEntitiesSelectedBy($selection['auditedEntity'], 'SELECT t0.id '.$selection['from'], ['hospital' => $hospitalId]);
            }

            $removed[$item] = 0;
            do {
                $deleted = (int) $this->connection->executeStatement(
                    \sprintf('DELETE FROM %s WHERE ctid IN (SELECT t0.ctid %s LIMIT %d)', $selection['table'], $selection['from'], self::BATCH_SIZE),
                    ['hospital' => $hospitalId],
                );
                $removed[$item] += $deleted;
            } while (self::BATCH_SIZE === $deleted);
        }

        return $removed;
    }

    /**
     * @return array<string, array{table: string, from: string, auditedEntity: string|null}> by item `<plugin>_<table>`
     */
    private function selections(): array
    {
        $selections = [];
        foreach ($this->removedPlugins->all() as $plugin => $tables) {
            foreach ($tables as $table) {
                $from = self::from($table, $tables, $this->connection->quoteSingleIdentifier(...));
                if (null !== $from) {
                    $selections[$plugin.'_'.$table->table] = [
                        'table' => $this->connection->quoteSingleIdentifier($table->table),
                        'from' => $from,
                        'auditedEntity' => $table->auditedEntity,
                    ];
                }
            }
        }

        return $selections;
    }

    /**
     * The FROM and WHERE part that selects the rows of a table that belong to the hospital `:hospital`, with the table
     * as `t0` and its parents joined by `id` up to the first one with a hospital column. Null when a parent is not in
     * the list of the plugin.
     *
     * @param list<PluginDataTable>    $tables of the plugin
     * @param callable(string): string $quote  quotes an identifier
     */
    public static function from(PluginDataTable $table, array $tables, callable $quote): ?string
    {
        $byName = [];
        foreach ($tables as $candidate) {
            $byName[$candidate->table] = $candidate;
        }

        $sql = 'FROM '.$quote($table->table).' t0';
        $current = $table;
        for ($alias = 0; $alias <= \count($tables); ++$alias) {
            if (null !== $current->hospitalColumn) {
                return $sql.\sprintf(' WHERE t%d.%s = :hospital', $alias, $quote($current->hospitalColumn));
            }
            if (null === $current->parentTable || null === $current->parentColumn) {
                return null;
            }

            $sql .= \sprintf(' JOIN %s t%d ON t%d.id = t%d.%s', $quote($current->parentTable), $alias + 1, $alias + 1, $alias, $quote($current->parentColumn));
            if (\in_array($current->parentTable, PluginDataTable::CORE_PARENTS, true)) {
                return $sql.\sprintf(' WHERE t%d.hospital_id = :hospital', $alias + 1);
            }

            $current = $byName[$current->parentTable] ?? null;
            if (!$current instanceof PluginDataTable) {
                return null;
            }
        }

        return null;
    }
}
