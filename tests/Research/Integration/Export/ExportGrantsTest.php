<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Export;

use App\Research\Application\Export\QueryViolation;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Infrastructure\Export\ExportConnection;
use App\Research\Infrastructure\Export\ExportGrants;
use App\Research\Infrastructure\Export\QueryGuard;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The database itself limits the export role to the allowlist (#1636, ADR 049). A role created inside the test
 * transaction stands in for the hosting's read-only user; each probe runs as that role in a savepoint, so a refused
 * query does not abort the test transaction, and the rollback removes the role. Which statements the grants consist
 * of is in the unit ExportGrantsTest; the probes here are a few representative ones.
 */
#[CoversClass(ExportGrants::class)]
final class ExportGrantsTest extends DatabaseKernelTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedProbes(): iterable
    {
        yield 'a blocked column only in WHERE' => ['SELECT count(*) FROM allocation WHERE case_id_hash IS NULL'];
        yield 'the hospital name' => ['SELECT name FROM hospital'];
        yield 'a user reference' => ['SELECT reviewed_by_id FROM indication_raw'];
        yield 'a table outside the allowlist' => ['SELECT count(*) FROM audit_log'];
    }

    public function testTheExportRoleReadsTheReleasedColumns(): void
    {
        $role = $this->limitedRole();

        $rows = $this->asRole($role, static fn (Connection $connection): array => $connection->fetchAllAssociative('SELECT a.urgency, a.hospital_id, h.location FROM allocation a JOIN hospital h ON h.id = a.hospital_id'));

        self::assertSame([], $rows);
    }

    #[DataProvider('refusedProbes')]
    public function testTheExportRoleIsRefusedEverythingElse(string $sql): void
    {
        $role = $this->limitedRole();

        $this->expectException(DriverException::class);
        $this->expectExceptionMessageIsOrContains('SQLSTATE[42501]');

        $this->asRole($role, static fn (Connection $connection): array => $connection->fetchAllAssociative($sql));
    }

    public function testBlanketReadAccessCountsAsUnrestricted(): void
    {
        $role = $this->role();
        $this->grantBlanketReadAccess($role);

        $state = $this->asRole($role, ExportConnection::inspect(...));

        self::assertSame(ExportConnection::UNRESTRICTED, $state);
    }

    public function testTheColumnPrivilegesCountAsReadOnly(): void
    {
        $role = $this->limitedRole();

        $state = $this->asRole($role, ExportConnection::inspect(...));

        self::assertSame(ExportConnection::READ_ONLY, $state);
    }

    public function testTheColumnPrivilegesReplaceBlanketReadAccess(): void
    {
        $role = $this->role();
        $this->grantBlanketReadAccess($role);
        self::getContainer()->get(ExportGrants::class)->apply($role);

        $state = $this->asRole($role, ExportConnection::inspect(...));

        self::assertSame(ExportConnection::READ_ONLY, $state);
    }

    public function testTheGuardNamesAColumnTheRoleMayNotRead(): void
    {
        $role = $this->limitedRole();
        $guard = self::getContainer()->get(QueryGuard::class);
        $sql = "SELECT a.urgency, count(*) AS n, array_agg(DISTINCT a.hospital_id) AS _hospital_ids FROM allocation a WHERE a.notes LIKE 'x%' GROUP BY a.urgency";

        $violations = $this->asRole($role, static fn (): array => $guard->check($sql, QueryKind::Aggregated));

        self::assertSame([QueryViolation::COLUMN_NOT_GRANTED], array_map(static fn (QueryViolation $violation): string => $violation->code, $violations));
    }

    public function testItNeverLimitsTheApplicationUser(): void
    {
        $current = (string) $this->connection()->fetchOne('SELECT current_user');

        $this->expectException(\RuntimeException::class);

        self::getContainer()->get(ExportGrants::class)->plan($current);
    }

    public function testItNeverLimitsAnUnknownRole(): void
    {
        $this->expectException(\RuntimeException::class);

        self::getContainer()->get(ExportGrants::class)->plan('research_missing_role');
    }

    private function grantBlanketReadAccess(string $role): void
    {
        $this->connection()->executeStatement(\sprintf('GRANT USAGE ON SCHEMA public TO %s', $role));
        $this->connection()->executeStatement(\sprintf('GRANT SELECT ON ALL TABLES IN SCHEMA public TO %s', $role));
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
