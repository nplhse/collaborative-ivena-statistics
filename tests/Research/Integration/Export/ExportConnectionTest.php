<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Export;

use App\Research\Application\Export\QueryViolation;
use App\Research\Infrastructure\Export\ExportConnection;
use App\Research\Infrastructure\Export\ExportGrants;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\AbstractManagerRegistry;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\Proxy;

/**
 * Whether the export connection can only read (ADR 045). The test environment shares the application user, which can
 * write; a role created inside the test transaction stands in for the hosting's read-only user and goes with the
 * rollback.
 */
final class ExportConnectionTest extends DatabaseKernelTestCase
{
    public function testTheApplicationUserCountsAsWritable(): void
    {
        $connection = self::getContainer()->get(ExportConnection::class);

        $state = $connection->state();

        self::assertSame(ExportConnection::WRITABLE, $state);
    }

    public function testAnEmptyUrlDisablesTheExport(): void
    {
        $connection = new ExportConnection(self::getContainer()->get(ManagerRegistry::class), '');

        $state = $connection->state();

        self::assertSame(ExportConnection::DISABLED, $state);
    }

    public function testWithoutAUrlThereIsNoConnection(): void
    {
        $connection = new ExportConnection(self::getContainer()->get(ManagerRegistry::class), null);

        $dbal = $connection->get();

        self::assertNull($dbal);
    }

    /**
     * The registry is the one double of a Doctrine type in these tests: the export connection takes the registry, and
     * a server that does not answer cannot be configured otherwise.
     */
    public function testAServerThatDoesNotAnswerIsReported(): void
    {
        $failing = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'port' => 1, 'user' => 'nobody', 'dbname' => 'nothing']);
        $unreachable = new ExportConnection(new class($failing) extends AbstractManagerRegistry {
            public function __construct(private readonly Connection $failing)
            {
                parent::__construct('test', ['research' => 'research'], [], 'research', 'default', Proxy::class);
            }

            #[\Override]
            protected function getService(string $name): Connection
            {
                return $this->failing;
            }

            #[\Override]
            protected function resetService(string $name): void
            {
            }
        }, 'postgresql://nobody@127.0.0.1:1/nothing');

        $state = $unreachable->state();

        self::assertSame(ExportConnection::UNREACHABLE, $state);
    }

    public function testARoleThatOnlyReadsCountsAsReadOnly(): void
    {
        $role = $this->role();
        self::getContainer()->get(ExportGrants::class)->apply($role);

        $state = $this->asRole($role, ExportConnection::inspect(...));

        self::assertSame(ExportConnection::READ_ONLY, $state);
    }

    public function testOneWritableTableMakesTheRoleWritable(): void
    {
        $role = $this->role();
        self::getContainer()->get(ExportGrants::class)->apply($role);
        $this->connection()->executeStatement(\sprintf('GRANT INSERT ON allocation TO %s', $role));

        $state = $this->asRole($role, ExportConnection::inspect(...));

        self::assertSame(ExportConnection::WRITABLE, $state);
    }

    public function testARoleThatReadsMoreThanTheAllowlistIsRefusedOutsideTheTestEnvironment(): void
    {
        $role = $this->role();
        $this->connection()->executeStatement(\sprintf('GRANT USAGE ON SCHEMA public TO %s', $role));
        $this->connection()->executeStatement(\sprintf('GRANT SELECT ON audit_log TO %s', $role));
        $production = new ExportConnection(self::getContainer()->get(ManagerRegistry::class), 'configured', true);

        $refusal = $this->asRole($role, $production->refusal(...));

        self::assertSame(QueryViolation::CONNECTION_UNRESTRICTED, $refusal);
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
