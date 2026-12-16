<?php

declare(strict_types=1);

namespace App\Research\Infrastructure\Export;

use App\Research\Application\Export\ExportAllowlist;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;

/**
 * Column privileges of the export role (#1636, ADR 049): the database itself limits the export connection to the
 * allowlisted tables without their blocked columns, so the EXPLAIN check becomes the second line of defence. Runs as
 * the owner of the tables (the application user): it revokes every privilege of the role on the tables it owns, then
 * grants USAGE on the schema and SELECT on the allowed columns. Running it again gives the same privileges; columns
 * added by later migrations stay closed until the allowlist names their table and the next run grants them.
 *
 * Internal-only columns (hospital IDs) are granted, because joins and counts need them; the EXPLAIN check keeps them
 * out of the result. Relations of extensions (PostGIS' spatial_ref_sys) are left alone.
 */
final readonly class ExportGrants
{
    /** Tables, views and sequences of the schema public that the current user owns, without extension members. */
    private const string OWNED_RELATIONS_SQL = <<<'SQL'
        SELECT c.relname, c.relkind = 'S' AS is_sequence
        FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'f', 'S')
          AND pg_get_userbyid(c.relowner) = current_user
          AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')
        ORDER BY c.relname
        SQL;

    private const string COLUMNS_SQL = <<<'SQL'
        SELECT table_name, column_name FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name IN (:tables)
        ORDER BY table_name, ordinal_position
        SQL;

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * The statements that set the privileges of $role, without running them.
     *
     * @return list<string>
     *
     * @throws DbalException
     * @throws \RuntimeException when $role is the current user, does not exist or an allowlisted table is missing
     */
    public function plan(string $role): array
    {
        if ($role === $this->connection->fetchOne('SELECT current_user')) {
            throw new \RuntimeException(\sprintf('The export role "%s" is the application user; its privileges stay as they are.', $role));
        }

        if (false === $this->connection->fetchOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$role])) {
            throw new \RuntimeException(\sprintf('The export role "%s" does not exist.', $role));
        }

        $tables = [];
        $sequences = [];
        foreach ($this->connection->fetchAllAssociative(self::OWNED_RELATIONS_SQL) as $row) {
            if (\in_array($row['is_sequence'], [true, 't', 1, '1'], true)) {
                $sequences[] = (string) $row['relname'];
            } else {
                $tables[] = (string) $row['relname'];
            }
        }

        $columns = [];
        foreach ($this->connection->fetchAllAssociative(self::COLUMNS_SQL, ['tables' => ExportAllowlist::TABLES], ['tables' => ArrayParameterType::STRING]) as $row) {
            $columns[(string) $row['table_name']][] = (string) $row['column_name'];
        }

        return self::statements($role, $tables, $sequences, $columns);
    }

    /**
     * Sets the privileges of $role in one transaction.
     *
     * @return list<string> the statements that ran
     *
     * @throws DbalException
     * @throws \RuntimeException see plan()
     */
    public function apply(string $role): array
    {
        $statements = $this->plan($role);
        $this->connection->transactional(static function (Connection $connection) use ($statements): void {
            foreach ($statements as $statement) {
                $connection->executeStatement($statement);
            }
        });

        return $statements;
    }

    /**
     * @param list<string>                $ownedTables    tables and views of the schema public the owner may grant on
     * @param list<string>                $ownedSequences sequences of the schema public the owner may grant on
     * @param array<string, list<string>> $columns        columns of the allowlisted tables, by table
     *
     * @return list<string>
     *
     * @throws \RuntimeException when an allowlisted table is missing or not owned
     */
    public static function statements(string $role, array $ownedTables, array $ownedSequences, array $columns): array
    {
        $grantee = self::quote($role);
        $statements = [];
        foreach ($ownedTables as $table) {
            $statements[] = \sprintf('REVOKE ALL ON TABLE %s FROM %s', self::quote($table), $grantee);
        }

        foreach ($ownedSequences as $sequence) {
            $statements[] = \sprintf('REVOKE ALL ON SEQUENCE %s FROM %s', self::quote($sequence), $grantee);
        }

        $statements[] = \sprintf('ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON TABLES FROM %s', $grantee);
        $statements[] = \sprintf('ALTER DEFAULT PRIVILEGES IN SCHEMA public REVOKE ALL ON SEQUENCES FROM %s', $grantee);
        $statements[] = \sprintf('GRANT USAGE ON SCHEMA public TO %s', $grantee);

        foreach (ExportAllowlist::TABLES as $table) {
            if (!\in_array($table, $ownedTables, true) || [] === ($columns[$table] ?? [])) {
                throw new \RuntimeException(\sprintf('The allowlisted table "%s" does not exist or belongs to another user.', $table));
            }

            $allowed = array_values(array_filter($columns[$table], static fn (string $column): bool => !ExportAllowlist::isBlocked($table, $column)));
            if ([] === $allowed) {
                continue;
            }

            $statements[] = \sprintf(
                'GRANT SELECT (%s) ON TABLE %s TO %s',
                implode(', ', array_map(self::quote(...), $allowed)),
                self::quote($table),
                $grantee,
            );
        }

        return $statements;
    }

    /**
     * A PostgreSQL identifier in double quotes, with its own double quotes doubled.
     *
     * @psalm-taint-escape sql
     */
    private static function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }
}
