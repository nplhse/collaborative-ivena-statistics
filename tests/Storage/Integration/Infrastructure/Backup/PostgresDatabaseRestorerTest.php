<?php

declare(strict_types=1);

namespace App\Tests\Storage\Integration\Infrastructure\Backup;

use App\Shared\Infrastructure\Monitoring\Messenger\MessengerQueueAccess;
use App\Storage\Application\Backup\BackupFailed;
use App\Storage\Infrastructure\Backup\PostgresDatabaseRestorer;
use App\Storage\Infrastructure\Backup\PostgresTools;
use App\Tests\Storage\Contract\DatabaseRestorerContract;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

/**
 * The schema switch against a scratch database of its own: renaming schema public in the test database would
 * break every other test. The scratch database is created once per class; every test starts from a fresh schema
 * public with three allocation rows. pg_restore is replaced (CI has no client tools of the server version); the
 * stand-in creates the restored tables with SQL. What the fake shares with it is in DatabaseRestorerContract; this
 * test adds the schemas, the dump filter, the row counts and the preflight.
 */
final class PostgresDatabaseRestorerTest extends DatabaseKernelTestCase
{
    use DatabaseRestorerContract;

    /** PostgreSQL cuts identifiers after 63 bytes. */
    private const int MAX_IDENTIFIER = 63;

    private static Connection $admin;

    private static Connection $scratch;

    private static string $database;

    /** @var list<string> */
    private array $lists = [];

    public static function setUpBeforeClass(): void
    {
        self::bootKernel();
        $params = self::getContainer()->get(Connection::class)->getParams();
        self::ensureKernelShutdown();

        self::$database = self::scratchName((string) ($params['dbname'] ?? 'app'));
        self::$admin = DriverManager::getConnection($params);
        self::$admin->executeStatement(sprintf('DROP DATABASE IF EXISTS %s WITH (FORCE)', self::$database));
        self::$admin->executeStatement(sprintf('CREATE DATABASE %s', self::$database));
        self::$scratch = DriverManager::getConnection(['dbname' => self::$database] + $params);
    }

    public static function tearDownAfterClass(): void
    {
        self::$scratch->close();
        // FORCE: a connection still referenced by an exception trace (Xdebug develop mode) would block the drop.
        self::$admin->executeStatement(sprintf('DROP DATABASE IF EXISTS %s WITH (FORCE)', self::$database));
        self::$admin->close();
    }

    protected function setUp(): void
    {
        foreach ($this->schemas() as $schema) {
            self::$scratch->executeStatement(sprintf('DROP SCHEMA %s CASCADE', self::$scratch->quoteSingleIdentifier($schema)));
        }
        self::$scratch->executeStatement('CREATE SCHEMA public');
        self::$scratch->executeStatement('CREATE TABLE public.allocation (id INT)');
        self::$scratch->executeStatement('INSERT INTO public.allocation VALUES (1), (2), (3)');
    }

    protected function tearDown(): void
    {
        if (self::$scratch->isTransactionActive()) {
            self::$scratch->rollBack();
        }
        parent::tearDown();
    }

    public function testStashRenamesSchemaPublicAndCreatesAnEmptyOne(): void
    {
        $restorer = $this->restorer();

        $restorer->stash(self::SUFFIX);

        self::assertSame([self::STASH, 'public'], $this->schemas());
    }

    public function testRestoreLeavesOutExtensionsPostgisSchemaPublicAndLockRows(): void
    {
        $restorer = $this->restorer();
        $restorer->stash(self::SUFFIX);

        $restorer->restore('/backups/x/database.dump');

        self::assertSame(
            ["3; 0 0 TABLE public hospital app\n4; 0 0 TABLE DATA public hospital app\n8; 0 0 TABLE public lock_keys app\n"],
            $this->lists,
        );
        self::assertSame(['hospital' => 2], $restorer->tableRows());
    }

    public function testDiscardDropsTheStashedSchema(): void
    {
        $restorer = $this->restorer();
        $stash = $restorer->stash(self::SUFFIX);
        $restorer->restore('/backups/x/database.dump');

        $restorer->discard($stash);

        self::assertSame(['public'], $this->schemas());
    }

    public function testRowCountsLeaveOutTheLockTable(): void
    {
        self::$scratch->executeStatement('CREATE TABLE public.lock_keys (key_id VARCHAR(64) PRIMARY KEY, key_token VARCHAR(44), key_expiration INT)');
        self::$scratch->executeStatement("INSERT INTO public.lock_keys VALUES ('backup-maintenance', 'token', 1795255789)");

        $rows = $this->restorer()->tableRows();

        self::assertSame(['allocation' => 3], $rows, 'locks are runtime state, not counted in the manifest (#1452)');
    }

    public function testClearLeavesNoCopyOfTheSchema(): void
    {
        $this->restorer()->clear();

        self::assertSame(['public'], $this->schemas());
    }

    public function testRollbackRenamesTheStashBackToPublic(): void
    {
        $restorer = $this->restorer();
        $stash = $restorer->stash(self::SUFFIX);
        $restorer->restore('/backups/x/database.dump');

        $restorer->rollback($stash);

        self::assertSame(['public'], $this->schemas());
    }

    public function testPreflightWithoutAQueueTableReturnsTheToolVersion(): void
    {
        $version = $this->restorer()->preflight();

        self::assertSame('pg_restore 18', $version);
    }

    public function testPreflightRefusesWhileQueuesHoldWork(): void
    {
        self::$scratch->executeStatement('CREATE TABLE messenger_messages (id SERIAL, queue_name VARCHAR(190))');
        self::$scratch->executeStatement("INSERT INTO messenger_messages (queue_name) VALUES ('failed'), ('async'), ('async'), ('import')");

        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessageIsOrContains('The message queues still hold work: async (2), import (1).');

        $this->restorer()->preflight();
    }

    public function testPreflightIgnoresFailedMessages(): void
    {
        self::$scratch->executeStatement('CREATE TABLE messenger_messages (id SERIAL, queue_name VARCHAR(190))');
        self::$scratch->executeStatement("INSERT INTO messenger_messages (queue_name) VALUES ('failed')");

        $version = $this->restorer()->preflight();

        self::assertSame('pg_restore 18', $version);
    }

    public function testPreflightRefusesWhenTheQueuesCannotBeRead(): void
    {
        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessageIsOrContains('waiting work cannot be seen');

        $this->restorer('redis://localhost')->preflight();
    }

    public function testPreflightRefusesAnOpenTransaction(): void
    {
        self::$scratch->beginTransaction();

        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessageIsOrContains('A database transaction is already open.');

        $this->restorer()->preflight();
    }

    public function testTheTargetComesFromTheTools(): void
    {
        $target = $this->restorer()->target();

        self::assertSame('app on db:5432', $target);
    }

    /**
     * The test database name plus "_restore", shortened with a hash of the full name when it would not fit, so
     * the ParaTest worker token at its end still keeps the names apart.
     */
    private static function scratchName(string $database): string
    {
        $name = $database.'_restore';
        if (\strlen($name) <= self::MAX_IDENTIFIER) {
            return $name;
        }

        $hash = substr(md5($database), 0, 12);

        return substr($database, 0, self::MAX_IDENTIFIER - \strlen('__restore') - 12).'_'.$hash.'_restore';
    }

    /**
     * The stand-in for pg_restore records the filtered table of contents in $this->lists.
     */
    #[\Override]
    protected function restorer(string $transportDsn = 'doctrine://default'): PostgresDatabaseRestorer
    {
        $toc = <<<'TOC'
            ;
            ; Archive created at 2026-11-20 18:38:24 UTC
            2; 2615 2200 SCHEMA - public pg_database_owner
            5; 3079 16385 EXTENSION - postgis
            6; 0 0 COMMENT - EXTENSION postgis
            3; 0 0 TABLE public hospital app
            7; 0 0 TABLE public spatial_ref_sys app
            4; 0 0 TABLE DATA public hospital app
            8; 0 0 TABLE public lock_keys app
            9; 0 0 TABLE DATA public lock_keys app
            TOC;

        $tools = $this->createStub(PostgresTools::class);
        $tools->method('version')->willReturn('pg_restore 18');
        $tools->method('target')->willReturn('app on db:5432');
        $tools->method('listDump')->willReturn($toc);
        $tools->method('restore')->willReturnCallback(function (string $dumpFile, string $list): void {
            $this->lists[] = implode("\n", array_filter(explode("\n", $list), static fn (string $line): bool => '' !== $line && !str_starts_with($line, ';')))."\n";
            self::$scratch->executeStatement('CREATE TABLE public.hospital (id INT)');
            self::$scratch->executeStatement('INSERT INTO public.hospital VALUES (1), (2)');
        });

        return new PostgresDatabaseRestorer(self::$scratch, $tools, new MessengerQueueAccess($transportDsn));
    }

    #[\Override]
    protected function leaveStash(string $name): void
    {
        self::$scratch->executeStatement('CREATE SCHEMA '.self::$scratch->quoteSingleIdentifier($name));
    }

    /**
     * @return list<string>
     */
    private function schemas(): array
    {
        /* @var list<string> */
        return self::$scratch->fetchFirstColumn("SELECT nspname FROM pg_namespace WHERE nspname NOT LIKE 'pg\\_%' AND nspname <> 'information_schema' ORDER BY nspname");
    }
}
