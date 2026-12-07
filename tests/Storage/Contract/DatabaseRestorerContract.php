<?php

declare(strict_types=1);

namespace App\Tests\Storage\Contract;

use App\Storage\Application\Backup\BackupFailed;
use App\Storage\Application\Contract\DatabaseRestorerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Expectations every DatabaseRestorerInterface meets (ADR 038, "Restore"; #1897), so that the fake used by the unit
 * tests of the restore behaves like PostgresDatabaseRestorer.
 *
 * Fixture of each implementation: the current database holds 3 allocation rows; restoring the dump produces 2
 * hospital rows.
 */
abstract class DatabaseRestorerContract extends KernelTestCase
{
    protected const string SUFFIX = '20261121t080000z';

    protected const string STASH = 'pre_restore_20261121t080000z';

    public function testStashMovesTheRowsAsideAndLeavesAnEmptyDatabase(): void
    {
        $restorer = $this->restorer();

        $stash = $restorer->stash(self::SUFFIX);

        self::assertSame(self::STASH, $stash);
        self::assertSame([], $restorer->tableRows());
    }

    public function testRollbackAfterARestoreBringsTheOldRowsBack(): void
    {
        $restorer = $this->restorer();
        $stash = $restorer->stash(self::SUFFIX);
        $restorer->restore('/backups/x/database.dump');

        $restorer->rollback($stash);

        self::assertSame(['allocation' => 3], $restorer->tableRows());
    }

    public function testDiscardKeepsTheRestoredRows(): void
    {
        $restorer = $this->restorer();
        $stash = $restorer->stash(self::SUFFIX);
        $restorer->restore('/backups/x/database.dump');

        $restorer->discard($stash);

        self::assertSame(['hospital' => 2], $restorer->tableRows());
    }

    public function testADiscardedStashCannotBeRolledBack(): void
    {
        $restorer = $this->restorer();
        $stash = $restorer->stash(self::SUFFIX);
        $restorer->restore('/backups/x/database.dump');
        $restorer->discard($stash);

        $this->expectException(BackupFailed::class);

        $restorer->rollback($stash);
    }

    public function testClearEmptiesTheDatabaseWithoutACopy(): void
    {
        $restorer = $this->restorer();

        $restorer->clear();

        self::assertSame([], $restorer->tableRows());
    }

    public function testRestoreAfterClearFillsTheEmptyDatabase(): void
    {
        $restorer = $this->restorer();
        $restorer->clear();

        $restorer->restore('/backups/x/database.dump');

        self::assertSame(['hospital' => 2], $restorer->tableRows());
    }

    public function testRefusesAStashThatAlreadyExists(): void
    {
        $restorer = $this->restorer();
        $this->leaveStash(self::STASH);

        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessage('The schema pre_restore_20261121t080000z already exists.');

        $restorer->stash(self::SUFFIX);
    }

    public function testARefusedStashKeepsTheRows(): void
    {
        $restorer = $this->restorer();
        $this->leaveStash(self::STASH);

        try {
            $restorer->stash(self::SUFFIX);
            self::fail('The stash should have been refused.');
        } catch (BackupFailed) {
        }

        self::assertSame(['allocation' => 3], $restorer->tableRows());
    }

    public function testRefusesASuffixThatIsNoSchemaName(): void
    {
        $restorer = $this->restorer();

        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessage('"pre_restore_2026-11-21" is not a valid schema name.');

        $restorer->stash('2026-11-21');
    }

    public function testARollbackWithoutAStashFailsAndChangesNothing(): void
    {
        $restorer = $this->restorer();

        try {
            $restorer->rollback('pre_restore_missing');
            self::fail('A rollback without the stashed schema should fail.');
        } catch (BackupFailed $failure) {
            self::assertStringStartsWith('The previous schema could not be moved back.', $failure->getMessage());
        }

        self::assertSame(['allocation' => 3], $restorer->tableRows());
    }

    /** The restorer of the fixture: 3 allocation rows now, 2 hospital rows after a restore. */
    abstract protected function restorer(): DatabaseRestorerInterface;

    /** Leaves a stash of that name behind, as an earlier restore that was not cleaned up would. */
    abstract protected function leaveStash(string $name): void;
}
