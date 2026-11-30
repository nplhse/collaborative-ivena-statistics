<?php

declare(strict_types=1);

namespace App\Storage\Infrastructure\Backup;

use App\Storage\Application\Backup\BackupFailed;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs an external backup tool with a time limit (#1890).
 *
 * pg_dump, pg_restore, `docker compose cp` and tar get BACKUP_TOOL_TIMEOUT (default 1800 seconds; 0: no limit), so a
 * tool that hangs on a lost connection, a lock or a stuck container ends the run instead of blocking it, and with it
 * the maintenance mode of a restore, for ever. A complete backup takes a few minutes, so 30 minutes per tool call is
 * a wide margin. Short calls (`--version`, removing temporary files) get SHORT_TIMEOUT.
 */
final class BackupProcess
{
    public const int DEFAULT_TIMEOUT = 1800;

    public const int SHORT_TIMEOUT = 60;

    /**
     * @param list<string>          $command
     * @param array<string, string> $environment
     * @param int                   $timeout     seconds; 0: no limit
     */
    public static function create(array $command, string $workingDirectory, int $timeout, array $environment = []): Process
    {
        $process = new Process($command, $workingDirectory, $environment);
        $process->setTimeout(0 === $timeout ? null : $timeout);

        return $process;
    }

    /**
     * @throws BackupFailed when the tool runs longer than the timeout of $process; it is stopped
     */
    public static function run(Process $process, string $label): Process
    {
        try {
            $process->run();
        } catch (ProcessTimedOutException $exception) {
            throw new BackupFailed(sprintf('%s was stopped after %d seconds.', $label, (int) $process->getTimeout()), 'The tool hung or ran longer than BACKUP_TOOL_TIMEOUT allows (default 1800 seconds). Check the database connection, locks held by other sessions and the disk; raise BACKUP_TOOL_TIMEOUT only if the backup really needs longer.', previous: $exception);
        }

        return $process;
    }

    /**
     * Cleanup after a run: a hanging cleanup must not hide the result (or the failure) of the run itself.
     */
    public static function runQuietly(Process $process, int $timeout = self::SHORT_TIMEOUT): void
    {
        $process->setTimeout($timeout);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
        }
    }
}
