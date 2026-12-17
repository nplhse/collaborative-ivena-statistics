<?php

declare(strict_types=1);

namespace App\Encounter\Infrastructure\Cleanup;

use Doctrine\DBAL\Connection;

/**
 * SQL condition "the encounter `e` has no clinical record" (ADR 037): `NOT EXISTS` for every single-column foreign key
 * to `encounter` that refuses a deletion (`RESTRICT` or no action), read from the database catalog, so tables of
 * disabled schema bundles count as well. Used by the cleanup and by the encounter list of the back office (#2698).
 */
final class NoRecordCondition
{
    public static function sql(Connection $connection): string
    {
        /** @var list<array{table: string, column: string}> $references */
        $references = $connection->fetchAllAssociative(
            "SELECT c.conrelid::regclass::text AS table, quote_ident(a.attname) AS column
             FROM pg_constraint c
             INNER JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = c.conkey[1]
             WHERE c.contype = 'f' AND c.confrelid = 'encounter'::regclass
               AND c.confdeltype IN ('r', 'a') AND cardinality(c.conkey) = 1
             ORDER BY 1, 2",
        );

        $conditions = array_map(
            static fn (array $reference): string => sprintf('NOT EXISTS (SELECT 1 FROM %s r WHERE r.%s = e.id)', $reference['table'], $reference['column']),
            $references,
        );

        return [] === $conditions ? 'TRUE' : implode(' AND ', $conditions);
    }
}
