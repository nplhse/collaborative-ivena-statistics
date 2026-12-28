<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Audit;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Removes personal values from stored audit entries without removing the entries (ADR 052, sections 1 and 8). Action,
 * entity, time, actor and the remaining fields stay; removed values become `null`. Entries are changed in place with
 * DBAL, so the change itself writes no new audit entry with the old values.
 */
final readonly class AuditPersonalValueEraser
{
    /** Request metadata that identifies the client (`AuditContext::requestMetadata()`). */
    public const array CONNECTION_METADATA_KEYS = ['clientIp', 'userAgent'];

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Removes IP address and user agent from the metadata of every entry the account caused.
     *
     * @return int number of entries changed
     */
    public function eraseConnectionMetadataOfActor(int $actorId): int
    {
        return (int) $this->connection->executeStatement(
            "UPDATE audit_log SET metadata = ((metadata::jsonb) - 'clientIp' - 'userAgent')::json
             WHERE actor_id = :actor AND metadata IS NOT NULL
               AND jsonb_exists_any(metadata::jsonb, ARRAY['clientIp', 'userAgent'])",
            ['actor' => $actorId],
        );
    }

    /**
     * Removes IP address and user agent from the metadata of every entry older than the cutoff (#1573, D10), in
     * batches, so a long backlog does not hold one large transaction.
     *
     * @return int number of entries changed
     */
    public function eraseConnectionMetadataBefore(\DateTimeImmutable $cutoff, int $batchSize = 5000): int
    {
        $changed = 0;
        do {
            $batch = (int) $this->connection->executeStatement(
                \sprintf("UPDATE audit_log SET metadata = ((metadata::jsonb) - 'clientIp' - 'userAgent')::json
                 WHERE id IN (
                     SELECT id FROM audit_log
                     WHERE occurred_at < :cutoff AND metadata IS NOT NULL
                       AND jsonb_exists_any(metadata::jsonb, ARRAY['clientIp', 'userAgent'])
                     ORDER BY id
                     LIMIT %d
                 )", $batchSize),
                ['cutoff' => $cutoff->format('Y-m-d H:i:s')],
            );
            $changed += $batch;
        } while ($batch >= $batchSize);

        return $changed;
    }

    /**
     * Sets `old` and `new` of the given fields to `null` in the changes of the entries about these entities.
     *
     * @param class-string $entityClass
     * @param list<string> $entityIds
     * @param list<string> $fields
     *
     * @return int number of entries changed
     */
    public function eraseFieldsOfEntities(string $entityClass, array $entityIds, array $fields): int
    {
        if ([] === $entityIds || [] === $fields) {
            return 0;
        }

        /** @var list<array{id: int|string, changes: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, changes FROM audit_log WHERE entity_class = :class AND entity_id IN (:ids)',
            ['class' => $entityClass, 'ids' => $entityIds],
            ['ids' => ArrayParameterType::STRING],
        );

        return $this->rewrite($rows, static fn (string $field, mixed $_): bool => \in_array($field, $fields, true));
    }

    /**
     * Empties `changes` of the entries about these entities, which were deleted (hospital data removal, ADR 052
     * section 9). Action, entity, time, actor and outcome stay.
     *
     * @param class-string     $entityClass
     * @param list<int|string> $entityIds
     */
    public function clearChangesOfEntities(string $entityClass, array $entityIds): void
    {
        foreach (array_chunk(array_map(strval(...), $entityIds), 1000) as $chunk) {
            $this->connection->executeStatement(
                \sprintf(
                    "UPDATE audit_log SET changes = '[]' WHERE entity_class = ? AND entity_id IN (%s) AND changes::text NOT IN ('[]', '{}')",
                    implode(', ', array_fill(0, \count($chunk), '?')),
                ),
                [$entityClass, ...$chunk],
            );
        }
    }

    /**
     * Empties `changes` of the entries about the entities the query selects, which are about to be deleted (hospital
     * data removal, ADR 052 section 9). Called before the deletion, because afterwards the ids are gone; one statement
     * however many rows the query selects, so large tables (allocations) need no list of ids in memory.
     *
     * @param string                    $entityClass the class as the audit log names it; it need not exist any more (a
     *                                               removed plugin, #2888)
     * @param string                    $idQuery     SELECT of one column with the entity ids, with named parameters
     * @param array<string, int|string> $parameters
     */
    public function clearChangesOfEntitiesSelectedBy(string $entityClass, string $idQuery, array $parameters): void
    {
        $this->connection->executeStatement(
            \sprintf(
                "UPDATE audit_log SET changes = '[]'
                 WHERE entity_class = :audit_entity_class
                   AND entity_id IN (SELECT CAST(removed.id AS VARCHAR) FROM (%s) AS removed(id))
                   AND changes::text NOT IN ('[]', '{}')",
                $idQuery,
            ),
            ['audit_entity_class' => $entityClass, ...$parameters],
        );
    }

    /**
     * Sets `old` and `new` of a field to `null` in the entries of an entity class where either equals the value.
     *
     * @param class-string $entityClass
     *
     * @return int number of entries changed
     */
    public function eraseFieldValue(string $entityClass, string $field, string $value): int
    {
        if ('' === $value) {
            return 0;
        }

        /** @var list<array{id: int|string, changes: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, changes FROM audit_log
             WHERE entity_class = :class
               AND ((changes::jsonb) -> :field ->> 'old' = :value OR (changes::jsonb) -> :field ->> 'new' = :value)",
            ['class' => $entityClass, 'field' => $field, 'value' => $value],
        );

        return $this->rewrite($rows, static fn (string $name, mixed $change): bool => $name === $field && \is_array($change)
            && (($change['old'] ?? null) === $value || ($change['new'] ?? null) === $value));
    }

    /**
     * Sets the given metadata keys to `null` in every entry where they hold the value (for example the username an
     * impersonation entry copied).
     *
     * @param list<string> $keys
     *
     * @return int number of entries changed
     */
    public function eraseMetadataValue(array $keys, string $value): int
    {
        $changed = 0;
        foreach ($keys as $key) {
            $changed += (int) $this->connection->executeStatement(
                'UPDATE audit_log SET metadata = jsonb_set(metadata::jsonb, ARRAY[:key], \'null\'::jsonb)::json
                 WHERE metadata IS NOT NULL AND (metadata::jsonb) ->> :key = :value',
                ['key' => $key, 'value' => $value],
            );
        }

        return $changed;
    }

    /**
     * @param list<array{id: int|string, changes: string}> $rows
     * @param \Closure(string, mixed): bool                $matches
     */
    private function rewrite(array $rows, \Closure $matches): int
    {
        $changed = 0;
        foreach ($rows as $row) {
            $changes = json_decode($row['changes'], true);
            if (!\is_array($changes)) {
                continue;
            }

            $touched = false;
            foreach ($changes as $name => $change) {
                if (!\is_string($name) || !$matches($name, $change)) {
                    continue;
                }

                if (\is_array($change) && null === ($change['old'] ?? null) && null === ($change['new'] ?? null)) {
                    continue;
                }

                $changes[$name] = ['old' => null, 'new' => null];
                $touched = true;
            }

            if ($touched) {
                $this->connection->executeStatement(
                    'UPDATE audit_log SET changes = :changes WHERE id = :id',
                    ['changes' => json_encode($changes, \JSON_THROW_ON_ERROR), 'id' => $row['id']],
                );
                ++$changed;
            }
        }

        return $changed;
    }
}
