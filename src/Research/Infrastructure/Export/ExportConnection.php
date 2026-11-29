<?php

declare(strict_types=1);

namespace App\Research\Infrastructure\Export;

use App\Research\Application\Export\ExportAllowlist;
use App\Research\Application\Export\QueryViolation;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The export connection of data extract requests (ADR 045). Without RESEARCH_DATABASE_URL there is none: query checks,
 * dry runs and exports stay disabled, and nothing falls back to the application user. In production it is the
 * hosting's read-only user; `state()` reports whether its role could write after all, or read more than the allowlist
 * (#1636).
 */
final readonly class ExportConnection
{
    public const string DISABLED = 'disabled';
    public const string READ_ONLY = 'read_only';
    public const string WRITABLE = 'writable';
    public const string UNRESTRICTED = 'unrestricted';
    public const string UNREACHABLE = 'unreachable';

    /**
     * True when the current role is a superuser, may create objects in the schema public or may change any of its
     * tables. Under SET ROLE it checks that role.
     */
    private const string WRITABLE_SQL = <<<'SQL'
        SELECT r.rolsuper
            OR has_schema_privilege(current_user, 'public', 'CREATE')
            OR EXISTS (
                SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p')
                  AND has_table_privilege(current_user, c.oid, 'INSERT, UPDATE, DELETE, TRUNCATE')
            )
        FROM pg_roles r WHERE r.rolname = current_user
        SQL;

    /**
     * True when the current role can read a relation of the schema public outside the allowlist (any column) or a
     * blocked column of an allowlisted table (#1636). Relations of extensions (PostGIS) do not count.
     */
    private const string UNRESTRICTED_SQL = <<<'SQL'
        SELECT EXISTS (
                SELECT 1 FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p', 'v', 'm', 'f')
                  AND c.relname NOT IN (:tables)
                  AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.classid = 'pg_class'::regclass AND d.objid = c.oid AND d.deptype = 'e')
                  AND has_any_column_privilege(current_user, c.oid, 'SELECT')
            ) OR EXISTS (
                SELECT 1 FROM pg_attribute a
                JOIN pg_class c ON c.oid = a.attrelid JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = 'public' AND a.attnum > 0 AND NOT a.attisdropped
                  AND c.relname IN (:tables)
                  AND (c.relname || '.' || a.attname IN (:blocked) OR a.attname IN (:userColumns))
                  AND has_column_privilege(current_user, c.oid, a.attnum, 'SELECT')
            )
        SQL;

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private ManagerRegistry $registry,
        #[Autowire(env: 'default::RESEARCH_DATABASE_URL')]
        private ?string $url,
        #[Autowire(env: 'default::RESEARCH_EXPECT_READ_ONLY')]
        private ?string $expectReadOnly = null,
    ) {
    }

    /**
     * Why checks, dry runs and exports must refuse this connection: its role could change data (#1690) or read more
     * than the allowlist (#1636). Null when it may be used. RESEARCH_EXPECT_READ_ONLY=0 accepts any connection, for the
     * test environment, which shares the application user.
     *
     * @return QueryViolation::CONNECTION_WRITABLE|QueryViolation::CONNECTION_UNRESTRICTED|null
     *
     * @throws DbalException
     */
    public function refusal(Connection $connection): ?string
    {
        if (\in_array($this->expectReadOnly, ['0', 'false'], true)) {
            return null;
        }

        return match (self::inspect($connection)) {
            self::WRITABLE => QueryViolation::CONNECTION_WRITABLE,
            self::UNRESTRICTED => QueryViolation::CONNECTION_UNRESTRICTED,
            default => null,
        };
    }

    public function isConfigured(): bool
    {
        return null !== $this->url && '' !== trim($this->url);
    }

    public function get(): ?Connection
    {
        if (!$this->isConfigured()) {
            return null;
        }

        $connection = $this->registry->getConnection('research');

        return $connection instanceof Connection ? $connection : null;
    }

    /** The database user of RESEARCH_DATABASE_URL, without connecting; null when exports are disabled. */
    public function role(): ?string
    {
        if (!$this->isConfigured()) {
            return null;
        }

        $user = parse_url((string) $this->url, \PHP_URL_USER);

        return \is_string($user) && '' !== $user ? rawurldecode($user) : null;
    }

    /**
     * Whether the export connection is set up and can only read (ADR 045): `disabled` without RESEARCH_DATABASE_URL,
     * `unreachable` when it fails, `writable` when its role could change data, `unrestricted` when it can read more
     * than the allowlist (#1636), else `read_only`.
     */
    public function state(): string
    {
        $connection = $this->get();
        if (!$connection instanceof Connection) {
            return self::DISABLED;
        }

        try {
            return self::inspect($connection);
        } catch (DbalException) {
            return self::UNREACHABLE;
        }
    }

    /**
     * @throws DbalException
     */
    public static function inspect(Connection $connection): string
    {
        if (self::isTrue($connection->fetchOne(self::WRITABLE_SQL))) {
            return self::WRITABLE;
        }

        $blocked = [];
        foreach (ExportAllowlist::BLOCKED_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $blocked[] = $table.'.'.$column;
            }
        }

        $unrestricted = $connection->fetchOne(
            self::UNRESTRICTED_SQL,
            ['tables' => ExportAllowlist::TABLES, 'blocked' => $blocked, 'userColumns' => ExportAllowlist::BLOCKED_USER_COLUMNS],
            ['tables' => ArrayParameterType::STRING, 'blocked' => ArrayParameterType::STRING, 'userColumns' => ArrayParameterType::STRING],
        );

        return self::isTrue($unrestricted) ? self::UNRESTRICTED : self::READ_ONLY;
    }

    private static function isTrue(mixed $value): bool
    {
        return \in_array($value, [true, 't', 1, '1'], true);
    }

    /**
     * Runs $work in a read-only transaction with a statement timeout, REPEATABLE READ so that all queries of one export
     * see the same data, and always rolls back. Inside an outer transaction (the test database wrapper) it becomes a
     * read-only savepoint.
     *
     * @template T
     *
     * @param callable(Connection): T $work
     *
     * @return T
     */
    public static function readOnly(Connection $connection, int $timeoutSeconds, callable $work): mixed
    {
        if (!$connection->isTransactionActive()) {
            $connection->setTransactionIsolation(TransactionIsolationLevel::REPEATABLE_READ);
        }

        $connection->beginTransaction();
        try {
            $connection->executeStatement('SET TRANSACTION READ ONLY');
            $connection->executeStatement(\sprintf("SET LOCAL statement_timeout = '%ds'", $timeoutSeconds));

            return $work($connection);
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
    }
}
