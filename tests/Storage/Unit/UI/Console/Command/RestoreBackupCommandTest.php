<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\UI\Console\Command;

use App\Storage\Application\Backup\BackupLocator;
use App\Storage\Application\Backup\BackupRestorer;
use App\Storage\Application\Backup\BackupSources;
use App\Storage\Application\Contract\ArchiveExtractorInterface;
use App\Storage\Application\Contract\MigrationCatalogInterface;
use App\Storage\UI\Console\Command\RestoreBackupCommand;
use App\Tests\Support\Storage\BackupDirectoryBuilder;
use App\Tests\Support\Storage\InMemoryDatabaseRestorer;
use App\Tests\Support\Storage\StorageFixtureDirectory;
use App\Tests\Support\Storage\StubBackupReaders;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Questions, exit codes and output of `app:backup:restore` on a real BackupRestorer with an in-memory database and
 * placeholder archives (the backup of BackupDirectoryBuilder: 4 allocations, 2 hospitals, 2 media files). What the
 * restore changes and undoes is in BackupRestorerTest; the functional RestoreBackupCommandTest runs the wired command.
 */
#[CoversClass(RestoreBackupCommand::class)]
final class RestoreBackupCommandTest extends TestCase
{
    private const string MIGRATION_1 = 'DoctrineMigrations\Version20260101000000';

    private const string MIGRATION_2 = 'DoctrineMigrations\Version20261119220659';

    private const string MIGRATION_3 = 'DoctrineMigrations\Version20261201000000';

    private const string SUFFIX = '20261121T080000Z';

    private StorageFixtureDirectory $fixture;

    private string $backup;

    private InMemoryDatabaseRestorer $database;

    #[\Override]
    protected function setUp(): void
    {
        $this->fixture = new StorageFixtureDirectory();
        $this->backup = BackupDirectoryBuilder::write($this->fixture->directory('backups'));
        $this->database = new InMemoryDatabaseRestorer();
        $this->fixture->file('app/media/current.txt', 3);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->fixture->remove();
    }

    public function testShowsWhatTheRestoreReplaces(): void
    {
        $tester = $this->tester();
        $tester->setInputs(['no']);

        $tester->execute(['backup' => $this->backup]);

        $display = $this->display($tester);
        self::assertStringContainsString('Created 2026-11-20 10:30:05 UTC with v0.3.0-beta (prod)', $display);
        self::assertStringContainsString('Database app on db:5432: replaced by 2 tables with 6 rows', $display);
        self::assertStringContainsString('Migrations same as this application', $display);
        self::assertStringContainsString('media '.$this->fixture->path.'/app/media: replaced by 2 files', $display);
        self::assertStringContainsString('imports '.$this->fixture->path.'/app/imports: created with 0 files', $display);
    }

    public function testChangesNothingOnNo(): void
    {
        $tester = $this->tester();
        $tester->setInputs(['no']);

        $status = $tester->execute(['backup' => $this->backup, '--apply' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('[NOTE] Nothing was changed.', $this->display($tester));
        self::assertSame([], $this->database->calls);
    }

    public function testRestoresAfterYes(): void
    {
        $tester = $this->tester();
        $tester->setInputs(['yes']);

        $status = $tester->execute(['backup' => $this->backup, '--apply' => true]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('[OK] Backup '.BackupDirectoryBuilder::NAME.' restored.', $this->display($tester));
        self::assertSame(['preflight', 'clear', 'restore database.dump'], $this->database->calls);
    }

    public function testWithoutApplyOnlyThePlanIsShown(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['backup' => $this->backup], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Dry run: nothing was changed. Re-run with --apply to restore', $this->display($tester));
        self::assertStringNotContainsString('Replace the database and files with backup', $this->display($tester));
        self::assertSame([], $this->database->calls);
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function cautions(): iterable
    {
        yield 'default' => [false, 'The current database is dropped before the backup is restored: if the restore fails, it is gone.'];
        yield '--keep-previous' => [true, 'They are kept until the restore is complete, so a failure is undone; this needs space for a second copy.'];
    }

    #[DataProvider('cautions')]
    public function testCautionsWhatHappensToTheCurrentState(bool $keepPrevious, string $caution): void
    {
        $tester = $this->tester();
        $tester->setInputs(['no']);

        $tester->execute(['backup' => $this->backup, '--keep-previous' => $keepPrevious]);

        self::assertStringContainsString($caution, $this->display($tester));
    }

    public function testAsksToRunTheMigrationsTheBackupIsBehind(): void
    {
        $tester = $this->tester(available: [self::MIGRATION_1, self::MIGRATION_2, self::MIGRATION_3]);

        $tester->execute(['backup' => $this->backup, '--apply' => true], ['interactive' => false]);

        $display = $this->display($tester);
        self::assertStringContainsString('Migrations 1 behind this application', $display);
        self::assertStringContainsString('[WARNING] The backup is 1 migration(s) behind this application.', $display);
        self::assertStringContainsString('* Run "php bin/console doctrine:migrations:migrate": 1 migration(s) are newer than the backup.', $display);
    }

    public function testListsTheReplacedDirectoriesWhenTheyAreKept(): void
    {
        $tester = $this->tester();

        $tester->execute(['backup' => $this->backup, '--apply' => true, '--keep-previous' => true], ['interactive' => false]);

        self::assertStringContainsString('* Remove the replaced directories once the application works: '.$this->fixture->path.'/app/media.pre-restore-'.self::SUFFIX, $this->display($tester));
    }

    public function testShowsTheWarningsOfTheRestore(): void
    {
        $this->database->failDiscard = true;
        $tester = $this->tester();

        $status = $tester->execute(['backup' => $this->backup, '--apply' => true, '--keep-previous' => true], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('[WARNING] The previous database schema pre_restore_'.strtolower(self::SUFFIX).' could not be removed: permission denied.', $this->display($tester));
    }

    public function testReportsTheFailureAndWhatItLeftBehind(): void
    {
        $this->database->restored = ['allocation' => 1, 'hospital' => 2];
        $tester = $this->tester();

        $status = $tester->execute(['backup' => $this->backup, '--apply' => true], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        $display = $this->display($tester);
        self::assertStringContainsString('[ERROR] Restore failed during "Database restore": The restored database differs from the manifest: allocation (1 instead of 4).', $display);
        self::assertStringContainsString('The files were not changed. The current database was dropped', $display);
    }

    public function testSaysNothingWasChangedWhenTheBackupCannotBeFound(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['backup' => 'missing', '--apply' => true], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        $display = $this->display($tester);
        self::assertStringContainsString('[ERROR] Restore failed: The backup missing does not exist.', $display);
        self::assertStringContainsString('Give a backup directory, or the name of a backup in', $display);
        self::assertStringContainsString('Nothing was changed.', $display);
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function verbosities(): iterable
    {
        yield 'verbose' => [OutputInterface::VERBOSITY_VERBOSE, false];
        yield 'very verbose' => [OutputInterface::VERBOSITY_VERY_VERBOSE, true];
    }

    #[DataProvider('verbosities')]
    public function testShowsTheUnderlyingErrorOnlyWhenVeryVerbose(int $verbosity, bool $shown): void
    {
        $extractor = new readonly class implements ArchiveExtractorInterface {
            #[\Override]
            public function extract(string $archiveFile, string $targetDirectory): void
            {
                throw new \RuntimeException('disk gone');
            }
        };
        $tester = $this->tester(extractor: $extractor);

        $tester->execute(['backup' => $this->backup, '--apply' => true], ['interactive' => false, 'verbosity' => $verbosity]);

        self::assertSame($shown, str_contains($tester->getDisplay(), 'RuntimeException: disk gone'));
    }

    /**
     * The display on one line, without the table padding and the margins of wrapped boxes.
     */
    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s*\n\s*!?\s*|\s{2,}/', ' ', $tester->getDisplay());
    }

    /**
     * @param list<string> $available
     */
    private function tester(array $available = [self::MIGRATION_1, self::MIGRATION_2], ?ArchiveExtractorInterface $extractor = null): CommandTester
    {
        $app = $this->fixture->path.'/app';
        $restorer = new BackupRestorer(
            StubBackupReaders::verifier(),
            $this->database,
            $extractor ?? StubBackupReaders::extractor(),
            new readonly class($available) implements MigrationCatalogInterface {
                /**
                 * @param list<string> $available
                 */
                public function __construct(private array $available)
                {
                }

                #[\Override]
                public function available(): array
                {
                    return $this->available;
                }

                #[\Override]
                public function namespaces(): array
                {
                    return ['DoctrineMigrations'];
                }
            },
            new BackupSources($app.'/imports', $app.'/media', $app.'/geo', $app.'/reference'),
            new LockFactory(new InMemoryStore()),
            new MockClock('2026-11-21 08:00:00 UTC'),
        );

        return new CommandTester(new RestoreBackupCommand(new BackupLocator($this->fixture->path.'/backups', $this->fixture->path), $restorer));
    }
}
