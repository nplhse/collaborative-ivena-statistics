<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * A version of the rows of some tables that changes with every write, for cache keys that must never outlive the
 * rows they were computed from (#1196, the same idea as the Explore list count of #1432).
 *
 * It combines PostgreSQL's write counters of the tables (inserted, updated and deleted tuples), committed and of the
 * current transaction, so a request sees its own uncommitted writes, with what resets or bypasses those counters:
 * the relfilenode of each table (TRUNCATE and VACUUM FULL give a new one), the database statistics reset time and the
 * server start. Writes of other connections reach the shared counters when their transaction ends; PostgreSQL may
 * hold them back for up to a few seconds, so a cache keyed on this can lag that long behind a write. A reset of the
 * counters of a single table is not seen; give cached entries a TTL for that case.
 */
final readonly class TableWriteVersion
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @param non-empty-list<string> $tables table names in the current schema
     */
    public function of(array $tables): string
    {
        $row = $this->connection->fetchAssociative(<<<'SQL'
SELECT
    (SELECT COALESCE(SUM(n_tup_ins + n_tup_upd + n_tup_del), 0) FROM pg_stat_user_tables WHERE relname IN (:tables)) AS committed_writes,
    (SELECT COALESCE(SUM(n_tup_ins + n_tup_upd + n_tup_del), 0) FROM pg_stat_xact_user_tables WHERE relname IN (:tables)) AS transaction_writes,
    (SELECT string_agg(pg_relation_filenode(c.oid)::text, ',' ORDER BY c.relname) FROM pg_class c
        WHERE c.relname IN (:tables) AND c.relnamespace = (SELECT oid FROM pg_namespace WHERE nspname = current_schema()) AND c.relkind IN ('r', 'p')) AS filenodes,
    COALESCE(pg_stat_get_db_stat_reset_time((SELECT oid FROM pg_database WHERE datname = current_database()))::text, '') AS stats_reset,
    pg_postmaster_start_time()::text AS server_start
SQL, ['tables' => $tables], ['tables' => ArrayParameterType::STRING]);

        return hash('xxh128', implode('|', false === $row ? [] : array_map(static fn (mixed $value): string => (string) $value, $row)));
    }
}
