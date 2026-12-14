<?php

declare(strict_types=1);

namespace App\Tests\Storage\Integration\Infrastructure\Backup;

use App\Storage\Application\Backup\BackupFailed;
use App\Storage\Application\Backup\DatabaseDump;
use App\Storage\Infrastructure\Backup\PostgresDatabaseDumper;
use App\Storage\Infrastructure\Backup\PostgresTools;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Storage\StorageFixtureDirectory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ConnectionException;

/**
 * The snapshot part against the test database; pg_dump itself is replaced, because CI has no client tools that
 * match the server version.
 *
 * The test connection is wrapped in a transaction (DAMA), so the dumper gets a connection of its own with the
 * same parameters: it sees the migrated schema, not the rows of this test.
 */
final class PostgresDatabaseDumperTest extends DatabaseKernelTestCase
{
    private StorageFixtureDirectory $fixture;

    /** @var list<Connection> */
    private array $connections = [];

    /** @var list<array{snapshot: string, inTransaction: bool}> */
    private array $dumps = [];

    protected function setUp(): void
    {
        $this->fixture = new StorageFixtureDirectory();
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }
        $this->fixture->remove();
        parent::tearDown();
    }

    public function testDumpsTheExportedSnapshotWhileItsTransactionIsOpen(): void
    {
        $connection = $this->ownConnection();

        $this->dump($connection);

        self::assertCount(1, $this->dumps);
        self::assertMatchesRegularExpression('/^[0-9A-F]+-[0-9A-F]+-\d+$/', $this->dumps[0]['snapshot']);
        self::assertTrue($this->dumps[0]['inTransaction'], 'pg_dump runs while the snapshot transaction is open.');
        self::assertFalse($connection->isTransactionActive(), 'The snapshot is closed after the dump.');
    }

    public function testNamesTheToolAndServerVersion(): void
    {
        $connection = $this->ownConnection();

        $dump = $this->dump($connection);

        self::assertSame('pg_dump (PostgreSQL) 18.4', $dump->dumpToolVersion);
        self::assertSame($connection->fetchOne('SHOW server_version'), $dump->serverVersion);
    }

    public function testCountsTheApplicationTablesSortedByName(): void
    {
        $dump = $this->dump($this->ownConnection());

        $tables = array_keys($dump->tableRows);

        self::assertContains('allocation', $tables);
        self::assertNotContains('spatial_ref_sys', $tables, 'PostGIS tables belong to the extension.');
        $sorted = $tables;
        sort($sorted, \SORT_STRING);
        self::assertSame($sorted, $tables);
    }

    public function testListsEveryExecutedMigrationInTimestampOrder(): void
    {
        $connection = $this->ownConnection();
        $migrations = (int) $connection->fetchOne('SELECT COUNT(*) FROM doctrine_migration_versions');

        $dump = $this->dump($connection);

        self::assertSame($migrations, $dump->tableRows['doctrine_migration_versions']);
        self::assertCount($migrations, $dump->executedMigrations);
        $timestamps = array_map(static fn (string $version): string => (string) preg_replace('/^.*Version(\d+).*$/', '$1', $version), $dump->executedMigrations);
        $ordered = $timestamps;
        sort($ordered, \SORT_STRING);
        self::assertSame($ordered, $timestamps);
        self::assertSame($dump->executedMigrations[$migrations - 1], $dump->latestMigration());
    }

    public function testFailsWhenTheDumpToolWritesNothing(): void
    {
        $connection = $this->ownConnection();
        $tools = $this->createStub(PostgresTools::class);
        $tools->method('version')->willReturn('pg_dump 18');
        $tools->method('dump')->willReturnCallback(static function (string $snapshot, string $file): void {
            touch($file);
        });

        try {
            new PostgresDatabaseDumper($connection, $tools)->dump($this->fixture->path.'/database.dump');
            self::fail('An empty dump should fail.');
        } catch (BackupFailed $failure) {
            self::assertSame('pg_dump wrote no data.', $failure->getMessage());
        }

        self::assertFalse($connection->isTransactionActive());
    }

    public function testClosesTheSnapshotWhenTheDumpToolFails(): void
    {
        $connection = $this->ownConnection();
        $tools = $this->createStub(PostgresTools::class);
        $tools->method('version')->willReturn('pg_dump 18');
        $tools->method('dump')->willThrowException(new BackupFailed('pg_dump failed with exit code 1: boom'));

        try {
            new PostgresDatabaseDumper($connection, $tools)->dump($this->fixture->path.'/database.dump');
            self::fail('The dump should fail.');
        } catch (BackupFailed $failure) {
            self::assertStringContainsString('boom', $failure->getMessage());
        }

        self::assertFalse($connection->isTransactionActive());
    }

    public function testRefusesAConnectionWithAnOpenTransaction(): void
    {
        $connection = $this->ownConnection();
        $connection->beginTransaction();

        try {
            new PostgresDatabaseDumper($connection, $this->createStub(PostgresTools::class))->dump($this->fixture->path.'/database.dump');
            self::fail('An open transaction should be refused.');
        } catch (BackupFailed $failure) {
            self::assertStringContainsString('already open', $failure->getMessage());
        } finally {
            $connection->rollBack();
        }
    }

    public function testPreflightReturnsTheToolVersion(): void
    {
        $tools = $this->createStub(PostgresTools::class);
        $tools->method('version')->willReturn('pg_dump 18');
        $dumper = new PostgresDatabaseDumper($this->ownConnection(), $tools);

        $version = $dumper->preflight();

        self::assertSame('pg_dump 18', $version);
    }

    public function testTheTargetComesFromTheTools(): void
    {
        $tools = $this->createStub(PostgresTools::class);
        $tools->method('target')->willReturn('app on db:5432');
        $dumper = new PostgresDatabaseDumper($this->ownConnection(), $tools);

        $target = $dumper->target();

        self::assertSame('app on db:5432', $target);
    }

    public function testPreflightFailsWhenTheDatabaseIsNotReachable(): void
    {
        $tools = $this->createStub(PostgresTools::class);
        $tools->method('version')->willReturn('pg_dump 18');
        // A real connection to a port where nothing listens.
        $connection = DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'port' => 1, 'user' => 'app', 'dbname' => 'app']);

        try {
            new PostgresDatabaseDumper($connection, $tools)->preflight();
            self::fail('An unreachable database should fail the preflight.');
        } catch (BackupFailed $failure) {
            self::assertSame('The database is not reachable.', $failure->getMessage());
            self::assertInstanceOf(ConnectionException::class, $failure->getPrevious());
        }
    }

    /**
     * Dumps with a stand-in for pg_dump that records the snapshot it was given and writes a few bytes.
     */
    private function dump(Connection $connection): DatabaseDump
    {
        $tools = $this->createStub(PostgresTools::class);
        $tools->method('version')->willReturnMap([['pg_dump', 'pg_dump (PostgreSQL) 18.4']]);
        $tools->method('dump')->willReturnCallback(function (string $snapshot, string $file) use ($connection): void {
            $this->dumps[] = ['snapshot' => $snapshot, 'inTransaction' => $connection->isTransactionActive()];
            file_put_contents($file, 'dump');
        });

        return new PostgresDatabaseDumper($connection, $tools)->dump($this->fixture->path.'/database.dump');
    }

    private function ownConnection(): Connection
    {
        self::bootKernel();
        $params = self::getContainer()->get(Connection::class)->getParams();

        $connection = DriverManager::getConnection($params);
        $this->connections[] = $connection;

        return $connection;
    }
}
