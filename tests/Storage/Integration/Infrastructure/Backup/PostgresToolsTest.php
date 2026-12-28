<?php

declare(strict_types=1);

namespace App\Tests\Storage\Integration\Infrastructure\Backup;

use App\Storage\Application\Backup\BackupFailed;
use App\Storage\Infrastructure\Backup\PostgresTools;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Storage\StorageFixtureDirectory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Failure paths only: they behave the same whether or not the client tools or Docker are installed. The connection
 * arguments themselves are covered by PostgresConnectionArgumentsTest.
 *
 * The processes run against 127.0.0.1:1, where nothing listens, so pg_dump and pg_restore fail at once if they are
 * installed. Docker mode is pointed at a compose file that does not exist, so `docker compose` can never reach a
 * real project, whatever COMPOSE_FILE or COMPOSE_PROJECT_NAME the shell sets.
 */
final class PostgresToolsTest extends DatabaseKernelTestCase
{
    private const string URL = 'postgresql://app:secret@127.0.0.1:1/app?serverVersion=18&charset=utf8';

    private const array COMPOSE_VARIABLES = ['COMPOSE_FILE', 'COMPOSE_PROJECT_NAME'];

    private StorageFixtureDirectory $fixture;

    /** @var array<string, mixed> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->fixture = new StorageFixtureDirectory();

        foreach (self::COMPOSE_VARIABLES as $name) {
            if (\array_key_exists($name, $_ENV)) {
                $this->environment[$name] = $_ENV[$name];
            }
        }
        // Symfony Process passes $_ENV to the child, before the variables of the shell.
        $_ENV['COMPOSE_FILE'] = $this->fixture->path.'/compose.yaml';
        $_ENV['COMPOSE_PROJECT_NAME'] = 'ivena-postgres-tools-test';
    }

    protected function tearDown(): void
    {
        foreach (self::COMPOSE_VARIABLES as $name) {
            unset($_ENV[$name]);
        }
        $_ENV += $this->environment;

        $this->fixture->remove();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function modes(): iterable
    {
        yield 'local' => [PostgresTools::LOCAL];
        yield 'docker' => [PostgresTools::DOCKER];
    }

    public function testDescribesTheTargetWithTheConnectedDatabase(): void
    {
        $connection = $this->connection();
        $tools = new PostgresTools($connection, 'postgresql://app:secret@db.example:5433/app', PostgresTools::LOCAL, $this->fixture->path);

        $target = $tools->target();

        self::assertSame($connection->getDatabase().' on db.example:5433', $target);
    }

    public function testExplainsAnUnreachableDatabase(): void
    {
        $tools = new PostgresTools($this->unreachableConnection(), self::URL, PostgresTools::LOCAL, $this->fixture->path);

        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessageIsOrContains('The database is not reachable.');

        $tools->target();
    }

    public function testRejectsAnUnknownMode(): void
    {
        $tools = new PostgresTools($this->unreachableConnection(), self::URL, 'ssh', $this->fixture->path);

        try {
            $tools->mode();
            self::fail('An unknown mode should fail.');
        } catch (BackupFailed $failure) {
            self::assertSame('BACKUP_PG_TOOLS is "ssh".', $failure->getMessage());
            self::assertStringContainsString('"local"', (string) $failure->hint);
        }
    }

    public function testReturnsTheVersionOutputOfATool(): void
    {
        // `true` ignores (BSD) or answers (GNU) --version and always exits 0, so the success path runs without
        // PostgreSQL client tools.
        $tools = new PostgresTools($this->unreachableConnection(), self::URL, PostgresTools::LOCAL, $this->fixture->path);

        $version = $tools->version('true');

        self::assertIsString($version);
    }

    public function testExplainsAToolThatCannotBeRun(): void
    {
        $tools = new PostgresTools($this->unreachableConnection(), self::URL, PostgresTools::LOCAL, $this->fixture->path);

        try {
            $tools->version('ivena-no-such-pg-tool');
            self::fail('A missing tool should fail.');
        } catch (BackupFailed $failure) {
            self::assertSame('ivena-no-such-pg-tool could not be run (local mode).', $failure->getMessage());
            self::assertStringContainsString('BACKUP_PG_TOOLS=docker', (string) $failure->hint);
        }
    }

    public function testExplainsTheDockerModeWhenTheServiceCannotBeReached(): void
    {
        $tools = new PostgresTools($this->unreachableConnection(), self::URL, PostgresTools::DOCKER, $this->fixture->path);

        try {
            $tools->version('pg_dump');
            self::fail('An unreachable Docker service should fail.');
        } catch (BackupFailed $failure) {
            self::assertSame('pg_dump could not be run (docker mode).', $failure->getMessage());
            self::assertStringContainsString('docker compose up -d database', (string) $failure->hint);
        }
    }

    #[DataProvider('modes')]
    public function testAFailedDumpNamesTheToolButNotThePassword(string $mode): void
    {
        $tools = new PostgresTools($this->connection(), self::URL, $mode, $this->fixture->path);

        try {
            $tools->dump('not-a-snapshot', $this->fixture->path.'/database.dump');
            self::fail('The dump should fail.');
        } catch (BackupFailed $failure) {
            self::assertStringStartsWith('pg_dump failed with exit code', $failure->getMessage());
            self::assertStringNotContainsString('secret', $failure->getMessage());
        }
    }

    /**
     * Only the Docker mode cleans up itself; a local pg_dump may leave a partial file, which BackupCreator removes
     * with the partial backup directory.
     */
    public function testAFailedDockerDumpLeavesNoFile(): void
    {
        $tools = new PostgresTools($this->connection(), self::URL, PostgresTools::DOCKER, $this->fixture->path);

        try {
            $tools->dump('not-a-snapshot', $this->fixture->path.'/database.dump');
        } catch (BackupFailed) {
        }

        self::assertFileDoesNotExist($this->fixture->path.'/database.dump');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function failedCopies(): iterable
    {
        yield 'local' => [PostgresTools::LOCAL, 'pg_restore failed with exit code'];
        // Docker mode fails at copying into the container: the compose file does not exist.
        yield 'docker' => [PostgresTools::DOCKER, 'docker compose cp failed with exit code'];
    }

    #[DataProvider('failedCopies')]
    public function testAFailedListingNamesTheFailedStep(string $mode, string $expected): void
    {
        $tools = new PostgresTools($this->unreachableConnection(), self::URL, $mode, $this->fixture->path);
        $dump = $this->fixture->file('database.dump', 10);

        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessageIsOrContains($expected);

        $tools->listDump($dump);
    }

    #[DataProvider('failedCopies')]
    public function testAFailedRestoreNamesTheFailedStepAndRemovesItsListFile(string $mode, string $expected): void
    {
        $temporary = $this->fixture->directory('tmp');
        $tools = new PostgresTools($this->connection(), self::URL, $mode, $this->fixture->path, $temporary);
        $dump = $this->fixture->file('database.dump', 10);

        try {
            $tools->restore($dump, "1; 0 0 TABLE public x app\n");
            self::fail('Restoring a damaged dump should fail.');
        } catch (BackupFailed $failure) {
            self::assertStringStartsWith($expected, $failure->getMessage());
            self::assertStringNotContainsString('secret', $failure->getMessage());
        }

        self::assertSame([], glob($temporary.'/*'), 'The list file is removed.');
    }

    #[DataProvider('modes')]
    public function testARestoreFailsBeforeAnyToolRunsWhenTheTemporaryDirectoryIsMissing(string $mode): void
    {
        $missing = $this->fixture->path.'/no-such-tmp';
        $tools = new PostgresTools($this->unreachableConnection(), self::URL, $mode, $this->fixture->path, $missing);

        try {
            $tools->restore($this->fixture->file('database.dump', 10), "1; 0 0 TABLE public x app\n");
            self::fail('A missing temporary directory should fail.');
        } catch (BackupFailed $failure) {
            // The unreachable connection would fail any tool call with "The database is not reachable."
            self::assertSame(sprintf('The restore list file cannot be written to %s.', $missing), $failure->getMessage());
        }
    }

    public function testARestoreFailsBeforeAnyToolRunsWhenTheTemporaryDirectoryIsNotWritable(): void
    {
        if (\function_exists('posix_getuid') && 0 === posix_getuid()) {
            self::markTestSkipped('Permissions are not enforced for root.');
        }

        $readOnly = $this->fixture->directory('tmp');
        chmod($readOnly, 0o500);
        $tools = new PostgresTools($this->unreachableConnection(), self::URL, PostgresTools::LOCAL, $this->fixture->path, $readOnly);

        try {
            $tools->restore($this->fixture->file('database.dump', 10), "1; 0 0 TABLE public x app\n");
            self::fail('A read-only temporary directory should fail.');
        } catch (BackupFailed $failure) {
            self::assertSame(sprintf('The restore list file cannot be written to %s.', $readOnly), $failure->getMessage());
        } finally {
            chmod($readOnly, 0o700);
        }

        self::assertSame([], glob($readOnly.'/*'));
    }

    private function connection(): Connection
    {
        self::bootKernel();

        return self::getContainer()->get(Connection::class);
    }

    /**
     * A real connection to a port where nothing listens; it fails at the first query.
     */
    private function unreachableConnection(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'port' => 1, 'user' => 'app', 'password' => 'secret', 'dbname' => 'app']);
    }
}
