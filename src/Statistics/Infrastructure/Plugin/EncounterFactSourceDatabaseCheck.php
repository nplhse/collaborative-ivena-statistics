<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Plugin;

use App\Plugin\Application\PluginDatabaseCheckInterface;
use App\Statistics\Application\FactSource\EncounterFactSourceRegistry;
use Doctrine\DBAL\Connection;

/**
 * Checks that the table or view of every encounter fact source exists with its columns, and that a table has a primary
 * or unique key on `encounter_id` alone (ADR 059, "Uniqueness"). The database cannot prove uniqueness for a view; that
 * rests on the construction of the view, its review and a contract test.
 */
final readonly class EncounterFactSourceDatabaseCheck implements PluginDatabaseCheckInterface
{
    private const array TABLE_KINDS = ['r', 'p'];

    private const array VIEW_KINDS = ['v', 'm'];

    public function __construct(
        private EncounterFactSourceRegistry $factSources,
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function problems(): array
    {
        $problems = [];
        foreach ($this->factSources->all() as $source) {
            $name = \sprintf('Encounter fact source "%s" of plugin "%s"', $source->key, $source->pluginKey);

            $kind = $this->connection->fetchOne(
                'SELECT c.relkind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = current_schema() AND c.relname = ?',
                [$source->table],
            );
            if (!\in_array($kind, [...self::TABLE_KINDS, ...self::VIEW_KINDS], true)) {
                $problems[] = \sprintf('%s: the table or view "%s" does not exist.', $name, $source->table);
                continue;
            }

            $columns = $this->connection->fetchFirstColumn(
                'SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ?',
                [$source->table],
            );
            $required = ['encounter_id'];
            foreach ($source->dimensions as $dimension) {
                $required[] = $dimension->column;
            }
            foreach ($source->measures as $measure) {
                $required[] = $measure->column;
            }
            foreach (array_values(array_unique(array_diff($required, $columns))) as $column) {
                $problems[] = \sprintf('%s: the column "%s" of "%s" does not exist.', $name, $column, $source->table);
            }

            if (\in_array($kind, self::TABLE_KINDS, true) && !$this->hasUniqueEncounterKey($source->table)) {
                $problems[] = \sprintf('%s: the table "%s" has no primary or unique key on encounter_id alone.', $name, $source->table);
            }
        }

        return $problems;
    }

    private function hasUniqueEncounterKey(string $table): bool
    {
        // A partial index (indpred) does not make encounter_id unique in the whole table.
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM pg_index i
             JOIN pg_class c ON c.oid = i.indrelid
             JOIN pg_namespace n ON n.oid = c.relnamespace
             JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = i.indkey[0]
             WHERE n.nspname = current_schema() AND c.relname = ? AND i.indisunique AND i.indnkeyatts = 1
               AND i.indpred IS NULL AND a.attname = ?',
            [$table, 'encounter_id'],
        );
    }
}
