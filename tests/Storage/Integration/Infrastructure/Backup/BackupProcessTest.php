<?php

declare(strict_types=1);

namespace App\Tests\Storage\Integration\Infrastructure\Backup;

use App\Storage\Application\Backup\BackupFailed;
use App\Storage\Infrastructure\Backup\BackupProcess;
use PHPUnit\Framework\TestCase;

/**
 * Runs `sleep` as a stand-in for a backup tool that hangs.
 */
final class BackupProcessTest extends TestCase
{
    public function testStopsAToolThatRunsLongerThanItsTimeout(): void
    {
        $process = BackupProcess::create(['sleep', '30'], sys_get_temp_dir(), 1);

        try {
            BackupProcess::run($process, 'pg_dump');
            self::fail('A hanging tool should be stopped.');
        } catch (BackupFailed $failure) {
            self::assertSame('pg_dump was stopped after 1 seconds.', $failure->getMessage());
            self::assertStringContainsString('BACKUP_TOOL_TIMEOUT', (string) $failure->hint);
        }

        self::assertFalse($process->isRunning());
    }

    public function testReturnsTheProcessOfAToolThatEndsInTime(): void
    {
        $process = BackupProcess::run(BackupProcess::create(['true'], sys_get_temp_dir(), 5), 'true');

        self::assertTrue($process->isSuccessful());
    }

    public function testZeroMeansNoLimit(): void
    {
        $process = BackupProcess::create(['true'], sys_get_temp_dir(), 0);

        self::assertNull($process->getTimeout());
    }

    public function testCleanupStopsAHangingToolWithoutThrowing(): void
    {
        $process = BackupProcess::create(['sleep', '30'], sys_get_temp_dir(), 0);

        BackupProcess::runQuietly($process, 1);

        self::assertFalse($process->isRunning());
    }

    public function testCleanupDoesNotThrowWhenItFails(): void
    {
        $process = BackupProcess::create(['false'], sys_get_temp_dir(), 0);

        BackupProcess::runQuietly($process);

        self::assertSame((float) BackupProcess::SHORT_TIMEOUT, $process->getTimeout());
    }
}
