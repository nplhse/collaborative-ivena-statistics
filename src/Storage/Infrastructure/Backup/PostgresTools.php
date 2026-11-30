<?php

declare(strict_types=1);

namespace App\Storage\Infrastructure\Backup;

use App\Storage\Application\Backup\BackupFailed;
use App\Storage\Application\Backup\BackupFormat;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

/**
 * Runs the PostgreSQL client tools for backups (ADR 038, "PostgreSQL tools").
 *
 * BACKUP_PG_TOOLS=local (default, the server) runs pg_dump from PATH against the configured connection, with the
 * password passed through PGPASSWORD and never as an argument. BACKUP_PG_TOOLS=docker (local development) runs
 * the tools inside the Docker Compose service `database` and copies files in and out with `docker compose cp`;
 * COMPOSE_PROJECT_NAME selects the project when the command runs from a git worktree.
 *
 * Host, port, user and password come from DATABASE_URL; the database name is asked from the open connection
 * (`current_database()`), so the test suffix (dbname_suffix) and the snapshot of PostgresDatabaseDumper always
 * refer to the same database; PostgresConnectionArguments turns both into the tool arguments. Every command is an
 * argument list; nothing goes through a shell.
 *
 * @psalm-suppress ClassMustBeFinal Not final: PostgresDatabaseDumperTest replaces it, because CI has no client
 *                 tools of the server version; Psalm does not analyse tests/.
 */
readonly class PostgresTools
{
    public const string LOCAL = 'local';

    public const string DOCKER = 'docker';

    private const string DOCKER_SERVICE = 'database';

    /** Tables PostGIS keeps in schema public; they belong to the extension, not to the application. */
    public const array POSTGIS_TABLES = ['spatial_ref_sys', 'geometry_columns', 'geography_columns'];

    /** Where the restore writes its temporary list file; the system temp directory unless a test passes one. */
    private string $temporaryDirectory;

    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Connection $connection,
        #[Autowire(env: 'resolve:DATABASE_URL')]
        private string $databaseUrl,
        #[Autowire(param: 'app.backup.pg_tools')]
        private string $mode,
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
        ?string $temporaryDirectory = null,
        #[Autowire(param: 'app.backup.tool_timeout')]
        private int $toolTimeout = BackupProcess::DEFAULT_TIMEOUT,
    ) {
        $this->temporaryDirectory = $temporaryDirectory ?? sys_get_temp_dir();
    }

    public function mode(): string
    {
        if (!\in_array($this->mode, [self::LOCAL, self::DOCKER], true)) {
            throw new BackupFailed(sprintf('BACKUP_PG_TOOLS is "%s".', $this->mode), 'Set BACKUP_PG_TOOLS to "local" (pg_dump on PATH) or "docker" (Docker Compose service "database").');
        }

        return $this->mode;
    }

    public function target(): string
    {
        return $this->connectionArguments()->target();
    }

    /**
     * @throws BackupFailed when the tool cannot be run
     */
    public function version(string $tool): string
    {
        $process = $this->process([...$this->prefix(), $tool, '--version']);
        $process->setTimeout(BackupProcess::SHORT_TIMEOUT);
        BackupProcess::run($process, $tool.' --version');
        if (!$process->isSuccessful()) {
            throw new BackupFailed(sprintf('%s could not be run (%s mode).', $tool, $this->mode()), self::LOCAL === $this->mode ? sprintf('Install the PostgreSQL client tools (%s on PATH, same major version as the server or newer), or set BACKUP_PG_TOOLS=docker for the local Docker database.', $tool) : 'Start the database with "docker compose up -d database"; from a git worktree also set COMPOSE_PROJECT_NAME to the project of the main checkout.');
        }

        return trim($process->getOutput());
    }

    /**
     * Dumps schema public in custom format into $targetFile, reading the exported snapshot $snapshot.
     *
     * @throws BackupFailed
     */
    public function dump(string $snapshot, string $targetFile): void
    {
        $arguments = ['--format=custom', '--schema=public', '--no-password', '--snapshot='.$snapshot];
        foreach (self::POSTGIS_TABLES as $table) {
            $arguments[] = '--exclude-table=public.'.$table;
        }
        foreach (BackupFormat::RUNTIME_TABLES as $table) {
            $arguments[] = '--exclude-table-data=public.'.$table;
        }

        if (self::DOCKER === $this->mode()) {
            $containerFile = '/tmp/ivena-backup-'.bin2hex(random_bytes(8)).'.dump';
            try {
                $this->mustRun([...$this->prefix(), 'pg_dump', ...$this->connectionArguments()->docker(), ...$arguments, '--file='.$containerFile], 'pg_dump');
                $this->mustRun(['docker', 'compose', 'cp', self::DOCKER_SERVICE.':'.$containerFile, $targetFile], 'docker compose cp');
            } finally {
                BackupProcess::runQuietly($this->process([...$this->prefix(), 'rm', '-f', $containerFile]));
            }

            return;
        }

        $connectionArguments = $this->connectionArguments();
        $this->mustRun(['pg_dump', ...$connectionArguments->local(), ...$arguments, '--file='.$targetFile], 'pg_dump', $connectionArguments->passwordEnvironment());
    }

    /**
     * Returns the table of contents of a custom-format dump (`pg_restore --list`); needs no database connection.
     *
     * @throws BackupFailed when pg_restore cannot read the dump
     */
    public function listDump(string $dumpFile): string
    {
        if (self::DOCKER === $this->mode()) {
            $containerFile = '/tmp/ivena-backup-'.bin2hex(random_bytes(8)).'.dump';
            try {
                $this->mustRun(['docker', 'compose', 'cp', $dumpFile, self::DOCKER_SERVICE.':'.$containerFile], 'docker compose cp');

                return $this->mustRun([...$this->prefix(), 'pg_restore', '--list', $containerFile], 'pg_restore');
            } finally {
                BackupProcess::runQuietly($this->process([...$this->prefix(), 'rm', '-f', $containerFile]));
            }
        }

        return $this->mustRun(['pg_restore', '--list', $dumpFile], 'pg_restore');
    }

    /**
     * Restores the entries of $list (a filtered `pg_restore --list`) from $dumpFile into the connected database.
     *
     * Runs in one transaction (--single-transaction --exit-on-error): either every entry is restored or none.
     * Ownership and privileges are not restored; the objects belong to the connecting user.
     *
     * @throws BackupFailed
     */
    public function restore(string $dumpFile, string $list): void
    {
        $arguments = ['--no-owner', '--no-acl', '--no-password', '--exit-on-error', '--single-transaction'];
        $listFile = $this->writeListFile($list);

        try {
            if (self::DOCKER === $this->mode()) {
                $suffix = bin2hex(random_bytes(8));
                $containerDump = '/tmp/ivena-restore-'.$suffix.'.dump';
                $containerList = '/tmp/ivena-restore-'.$suffix.'.list';
                try {
                    $this->mustRun(['docker', 'compose', 'cp', $dumpFile, self::DOCKER_SERVICE.':'.$containerDump], 'docker compose cp');
                    $this->mustRun(['docker', 'compose', 'cp', $listFile, self::DOCKER_SERVICE.':'.$containerList], 'docker compose cp');
                    $this->mustRun([...$this->prefix(), 'pg_restore', ...$this->connectionArguments()->docker(), ...$arguments, '--use-list='.$containerList, $containerDump], 'pg_restore');
                } finally {
                    BackupProcess::runQuietly($this->process([...$this->prefix(), 'rm', '-f', $containerDump, $containerList]));
                }

                return;
            }

            $connectionArguments = $this->connectionArguments();
            $this->mustRun(['pg_restore', ...$connectionArguments->local(), ...$arguments, '--use-list='.$listFile, $dumpFile], 'pg_restore', $connectionArguments->passwordEnvironment());
        } finally {
            @unlink($listFile);
        }
    }

    /**
     * Writes the restore list to a private temporary file before any tool runs.
     *
     * @throws BackupFailed when the file cannot be created or written
     */
    private function writeListFile(string $list): string
    {
        // tempnam() falls back to the system temp directory when the given one is missing or not writable; check first.
        $listFile = is_dir($this->temporaryDirectory) && is_writable($this->temporaryDirectory) ? @tempnam($this->temporaryDirectory, 'ivena-restore-') : false;
        if (false === $listFile) {
            throw new BackupFailed(sprintf('The restore list file cannot be created in %s.', $this->temporaryDirectory), 'Check that the temporary directory exists and is writable by the user running the restore (sys_get_temp_dir(), TMPDIR).');
        }

        if (!@chmod($listFile, 0o600) || false === @file_put_contents($listFile, $list)) {
            @unlink($listFile);

            throw new BackupFailed(sprintf('The restore list file cannot be written in %s.', $this->temporaryDirectory), 'Check the free disk space and the permissions of the temporary directory.');
        }

        return $listFile;
    }

    /**
     * @return list<string>
     */
    private function prefix(): array
    {
        return self::DOCKER === $this->mode() ? ['docker', 'compose', 'exec', '-T', self::DOCKER_SERVICE] : [];
    }

    /**
     * @throws BackupFailed when the database is not reachable
     */
    private function connectionArguments(): PostgresConnectionArguments
    {
        try {
            $database = (string) $this->connection->fetchOne('SELECT current_database()');
        } catch (\Throwable $exception) {
            throw new BackupFailed('The database is not reachable.', 'Check DATABASE_URL and that PostgreSQL is running.', previous: $exception);
        }

        return PostgresConnectionArguments::fromUrl($this->databaseUrl, $database);
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $environment
     *
     * @throws BackupFailed
     */
    private function mustRun(array $command, string $label, array $environment = []): string
    {
        $process = BackupProcess::run($this->process($command, $environment), $label);
        if (!$process->isSuccessful()) {
            throw new BackupFailed(sprintf('%s failed with exit code %d: %s', $label, (int) $process->getExitCode(), $this->excerpt($process->getErrorOutput())), 'Check that the database is reachable and that the client tools match the server version.');
        }

        return $process->getOutput();
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $environment
     */
    private function process(array $command, array $environment = []): Process
    {
        return BackupProcess::create($command, $this->projectDir, $this->toolTimeout, $environment);
    }

    private function excerpt(string $errorOutput): string
    {
        $errorOutput = trim($errorOutput);

        return '' === $errorOutput ? '(no error output)' : mb_substr($errorOutput, 0, 500);
    }
}
