<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\UI\Console\Command;

use App\Content\Application\Contract\MediaIntegrityCheckerInterface;
use App\Content\Application\Media\MediaIntegrityReport;
use App\Content\Application\Media\MediaMaintenanceException;
use App\Content\UI\Console\Command\VerifyMediaCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * How `app:media:verify` reports a result, with a stubbed checker. What the check finds is covered by
 * MediaIntegrityCheckerTest (integration); that the command reaches the real checker by the functional
 * VerifyMediaCommandTest.
 */
#[CoversClass(VerifyMediaCommand::class)]
final class VerifyMediaCommandTest extends TestCase
{
    /** @var list<array{bool, bool}> */
    private array $calls = [];

    public function testPassesTheOptionsToTheChecker(): void
    {
        $tester = $this->tester($this->report());

        $tester->execute(['--full' => true]);

        self::assertSame([[true, true]], $this->calls);
    }

    public function testIntactFilesPass(): void
    {
        $tester = $this->tester($this->report(files: 2, bytes: 2048, hashed: 2));

        $status = $tester->execute(['--apply' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Stored files 2 (2 KiB)', $this->display($tester));
        self::assertStringContainsString('The media files match the media library.', $this->display($tester));
    }

    /**
     * @return iterable<string, array{array{missing?: list<string>, damaged?: list<string>}, string}>
     */
    public static function problems(): iterable
    {
        yield 'missing' => [['missing' => ['originals/2026/10/a.png']], 'Media items whose file is missing: - originals/2026/10/a.png'];
        yield 'damaged' => [['damaged' => ['originals/2026/10/b.png']], 'Files that differ from their media item (size or checksum): - originals/2026/10/b.png'];
    }

    /**
     * @param array{missing?: list<string>, damaged?: list<string>} $problem
     */
    #[DataProvider('problems')]
    public function testMissingOrDamagedFilesFailAndAreNamed(array $problem, string $listed): void
    {
        $tester = $this->tester($this->report(...$problem));

        $status = $tester->execute(['--apply' => true]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString($listed, $this->display($tester));
        self::assertStringContainsString('Media files are missing or damaged. Restore them from a backup.', $this->display($tester));
    }

    public function testADryRunNamesWhatWouldBeDeleted(): void
    {
        $tester = $this->tester($this->report(orphansKept: ['originals/a.png', 'originals/b.png'], deletionBlockedReason: MediaIntegrityReport::BLOCKED_DRY_RUN));

        $status = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Orphans that would be deleted 2', $this->display($tester));
        self::assertStringContainsString('Orphans kept -', $this->display($tester));
        self::assertStringNotContainsString('younger than the grace period', $this->display($tester));
        self::assertStringContainsString('Dry run finished; nothing was changed.', $this->display($tester));
    }

    public function testOrphansWithinTheGracePeriodAreKeptForALaterRun(): void
    {
        $tester = $this->tester($this->report(orphansDeleted: ['originals/old.png'], orphansKept: ['originals/new.png']));

        $tester->execute(['--apply' => true]);

        self::assertStringContainsString('Orphans deleted 1', $this->display($tester));
        self::assertStringContainsString('Orphans kept 1', $this->display($tester));
        self::assertStringContainsString('1 orphan(s) are younger than the grace period and are deleted by a later run.', $this->display($tester));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function blockedDeletions(): iterable
    {
        yield 'empty library' => [MediaIntegrityReport::BLOCKED_EMPTY_LIBRARY, 'No orphan was deleted: the media library is empty.'];
        yield 'too many orphans' => [MediaIntegrityReport::BLOCKED_ORPHAN_SHARE, 'No orphan was deleted: they are too many to be leftovers.'];
    }

    #[DataProvider('blockedDeletions')]
    public function testABlockedDeletionSaysWhy(string $reason, string $warning): void
    {
        $tester = $this->tester($this->report(orphansKept: ['originals/a.png'], deletionBlockedReason: $reason));

        $status = $tester->execute(['--apply' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString($warning, $this->display($tester));
        self::assertStringNotContainsString('younger than the grace period', $this->display($tester));
    }

    public function testFilesOutsideTheLayoutAreListed(): void
    {
        $tester = $this->tester($this->report(unexpected: ['notes.txt']));

        $status = $tester->execute(['--apply' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Files outside the storage layout (reported only): - notes.txt', $this->display($tester));
    }

    public function testLongListsShowTwentyItemsAndCountTheRest(): void
    {
        $tester = $this->tester($this->report(unexpected: array_map(static fn (int $i): string => sprintf('note-%02d.txt', $i), range(1, 22))));

        $tester->execute(['--apply' => true]);

        self::assertStringContainsString('- note-20.txt', $this->display($tester));
        self::assertStringNotContainsString('note-21.txt', $this->display($tester));
        self::assertStringContainsString('… and 2 more', $this->display($tester));
    }

    public function testDeletedOrphansAreListedOnlyWhenVerbose(): void
    {
        $quiet = $this->tester($this->report(orphansDeleted: ['originals/old.png']));
        $verbose = $this->tester($this->report(orphansDeleted: ['originals/old.png']));

        $quiet->execute(['--apply' => true]);
        $verbose->execute(['--apply' => true], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        self::assertStringNotContainsString('Deleted orphans:', $this->display($quiet));
        self::assertStringContainsString('Deleted orphans: - originals/old.png', $this->display($verbose));
    }

    public function testFailsWhileABackupHoldsTheFiles(): void
    {
        $tester = $this->tester(new MediaMaintenanceException('A backup, restore or media task is running.'));

        $status = $tester->execute(['--apply' => true]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('A backup, restore or media task is running.', $this->display($tester));
    }

    /**
     * @param list<string> $missing
     * @param list<string> $damaged
     * @param list<string> $orphansDeleted
     * @param list<string> $orphansKept
     * @param list<string> $unexpected
     */
    private function report(
        int $files = 1,
        int $bytes = 1024,
        int $hashed = 1,
        array $missing = [],
        array $damaged = [],
        array $orphansDeleted = [],
        array $orphansKept = [],
        array $unexpected = [],
        ?string $deletionBlockedReason = null,
    ): MediaIntegrityReport {
        return new MediaIntegrityReport(
            checkedAt: new \DateTimeImmutable('2026-11-01 03:00:00'),
            full: false,
            files: $files,
            bytes: $bytes,
            hashed: $hashed,
            missing: $missing,
            damaged: $damaged,
            orphansDeleted: $orphansDeleted,
            orphansKept: $orphansKept,
            leftoversDeleted: 0,
            unexpected: $unexpected,
            deletionBlockedReason: $deletionBlockedReason,
        );
    }

    private function tester(MediaIntegrityReport|MediaMaintenanceException $result): CommandTester
    {
        $checker = $this->createStub(MediaIntegrityCheckerInterface::class);
        $checker->method('check')->willReturnCallback(function (bool $full, bool $dryRun) use ($result): MediaIntegrityReport {
            $this->calls[] = [$full, $dryRun];
            if ($result instanceof MediaMaintenanceException) {
                throw $result;
            }

            return $result;
        });

        return new CommandTester(new VerifyMediaCommand($checker));
    }

    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/[\s!\[\]]+/u', ' ', $tester->getDisplay());
    }
}
