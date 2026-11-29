<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Export;

use App\Research\Application\Export\QueryViolation;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Infrastructure\Export\ExportConnection;
use App\Research\Infrastructure\Export\ExportGrants;
use App\Research\Infrastructure\Export\QueryGuard;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The database itself limits the export role to the allowlist (#1636, ADR 049). A role created inside the test
 * transaction stands in for the hosting's read-only user; each probe runs as that role in a savepoint, so a refused
 * query does not abort the test transaction, and the rollback removes the role.
 */
#[CoversClass(ExportGrants::class)]
final class ExportGrantsTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function probeProvider(): iterable
    {
        yield 'count of allocations' => ['SELECT count(*) FROM allocation', true];
        yield 'released allocation columns' => ['SELECT a.urgency, a.hospital_id FROM allocation a JOIN hospital h ON h.id = a.hospital_id', true];
        yield 'released hospital column' => ['SELECT h.location FROM hospital h', true];
        yield 'blocked column' => ['SELECT notes FROM allocation', false];
        yield 'blocked column only in WHERE' => ['SELECT count(*) FROM allocation WHERE case_id_hash IS NULL', false];
        yield 'hospital name' => ['SELECT name FROM hospital', false];
        yield 'review comment' => ['SELECT review_comment FROM indication_raw', false];
        yield 'user reference' => ['SELECT reviewed_by_id FROM indication_raw', false];
        yield 'user accounts' => ['SELECT count(*) FROM "user"', false];
        yield 'audit log' => ['SELECT count(*) FROM audit_log', false];
        yield 'imports' => ['SELECT count(*) FROM import', false];
    }

    #[DataProvider('probeProvider')]
    public function testTheExportRoleReadsOnlyTheReleasedColumns(string $sql, bool $readable): void
    {
        $role = $this->limitedRole();

        $refused = $this->asRole($role, static function (Connection $connection) use ($sql): bool {
            try {
                $connection->fetchAllAssociative($sql);

                return false;
            } catch (DriverException $exception) {
                return '42501' === $exception->getSQLState();
            }
        });

        self::assertSame(!$readable, $refused);
    }

    /**
     * @return iterable<string, array{bool, bool, string}>
     */
    public static function stateProvider(): iterable
    {
        yield 'blanket read access' => [true, false, ExportConnection::UNRESTRICTED];
        yield 'column privileges' => [false, true, ExportConnection::READ_ONLY];
        yield 'blanket read access, then column privileges' => [true, true, ExportConnection::READ_ONLY];
    }

    #[DataProvider('stateProvider')]
    public function testOnlyTheLimitedRoleCountsAsReadOnly(bool $blanket, bool $grants, string $expected): void
    {
        $role = $this->role();
        if ($blanket) {
            $this->connection()->executeStatement(\sprintf('GRANT USAGE ON SCHEMA public TO %s', $role));
            $this->connection()->executeStatement(\sprintf('GRANT SELECT ON ALL TABLES IN SCHEMA public TO %s', $role));
        }
        if ($grants) {
            self::getContainer()->get(ExportGrants::class)->apply($role);
        }

        $state = $this->asRole($role, ExportConnection::inspect(...));

        self::assertSame($expected, $state);
    }

    public function testTheGuardNamesAColumnTheRoleMayNotRead(): void
    {
        $role = $this->limitedRole();
        $guard = self::getContainer()->get(QueryGuard::class);
        $sql = "SELECT a.urgency, count(*) AS n, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a WHERE a.notes LIKE 'x%' GROUP BY a.urgency";

        $violations = $this->asRole($role, static fn (): array => $guard->check($sql, QueryKind::Aggregated));

        self::assertSame([QueryViolation::COLUMN_NOT_GRANTED], array_map(static fn (QueryViolation $violation): string => $violation->code, $violations));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedRoleProvider(): iterable
    {
        yield 'the application user' => ['current'];
        yield 'an unknown role' => ['research_missing_role'];
    }

    #[DataProvider('refusedRoleProvider')]
    public function testItNeverLimitsTheApplicationUserOrAnUnknownRole(string $role): void
    {
        $role = 'current' === $role ? (string) $this->connection()->fetchOne('SELECT current_user') : $role;
        $this->expectException(\RuntimeException::class);

        self::getContainer()->get(ExportGrants::class)->plan($role);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function role(): string
    {
        $role = 'research_ro_'.bin2hex(random_bytes(4));
        $this->connection()->executeStatement(\sprintf('CREATE ROLE %s NOLOGIN', $role));

        return $role;
    }

    private function limitedRole(): string
    {
        $role = $this->role();
        self::getContainer()->get(ExportGrants::class)->apply($role);

        return $role;
    }

    /**
     * Runs $work as $role in a savepoint that is always rolled back, which also ends the role switch.
     *
     * @template T
     *
     * @param callable(Connection): T $work
     *
     * @return T
     */
    private function asRole(string $role, callable $work): mixed
    {
        $connection = $this->connection();
        $connection->beginTransaction();
        try {
            $connection->executeStatement(\sprintf('SET LOCAL ROLE %s', $role));

            return $work($connection);
        } finally {
            $connection->rollBack();
        }
    }
}
