<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\UI\Console\Command;

use App\Storage\Application\Backup\ArchivedFiles;
use App\Storage\Application\Backup\BackupCreator;
use App\Storage\Application\Backup\BackupFailed;
use App\Storage\Application\Backup\BackupSources;
use App\Storage\Application\Backup\DatabaseDump;
use App\Storage\Application\Backup\FileComponentSource;
use App\Storage\Application\Contract\DatabaseDumperInterface;
use App\Storage\Application\Contract\FileArchiverInterface;
use App\Storage\Application\Contract\StorageLayoutDetectorInterface;
use App\Storage\Application\Layout\ReleaseDirectory;
use App\Storage\Application\Layout\StorageLayout;
use App\Storage\UI\Console\Command\CreateBackupCommand;
use App\Tests\Support\Storage\StorageFixtureDirectory;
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
 * Questions, exit codes and output of `app:backup:create` on a real BackupCreator with a fake dump (4 bytes) and a
 * fake media archive (3 bytes plus a 5-byte checksum list). How the backup is written and cleaned up after a failure
 * is in BackupCreatorTest; the functional CreateBackupCommandTest runs the wired command.
 */
#[CoversClass(CreateBackupCommand::class)]
final class CreateBackupCommandTest extends TestCase
{
    private const string NAME = 'ivena-stats-full-20261120T103005Z';

    private StorageFixtureDirectory $fixture;

    private string $target;

    #[\Override]
    protected function setUp(): void
    {
        $this->fixture = new StorageFixtureDirectory();
        $this->target = $this->fixture->path.'/backups';
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->fixture->remove();
    }

    public function testShowsThePlan(): void
    {
        $tester = $this->tester();

        $tester->execute(['--target-dir' => $this->target], ['interactive' => false]);

        $display = $this->display($tester);
        self::assertStringContainsString('Backup '.$this->target.'/'.self::NAME, $display);
        self::assertStringContainsString('Database app on db:5432', $display);
        self::assertStringContainsString('imports '.$this->fixture->path.'/imports (without pending)', $display);
        self::assertStringContainsString('geo '.$this->fixture->path.'/geo ', $display);
    }

    public function testCreatesTheBackupAfterYesAndNamesItsSize(): void
    {
        $tester = $this->tester();
        $tester->setInputs(['yes']);

        $status = $tester->execute(['--target-dir' => $this->target]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('[OK] Backup '.self::NAME.' created (12 B).', $this->display($tester), '4 + 3 + 5 bytes of payload');
        self::assertDirectoryExists($this->target.'/'.self::NAME);
    }

    public function testShowsEveryStepWithItsDetails(): void
    {
        $tester = $this->tester();

        $tester->execute(['--target-dir' => $this->target], ['interactive' => false]);

        $display = $this->display($tester);
        self::assertStringContainsString('Database dump ----', $display);
        self::assertStringContainsString('✔ 1 tables, 4 rows', $display);
    }

    public function testWritesNothingOnNo(): void
    {
        $tester = $this->tester();
        $tester->setInputs(['no']);

        $status = $tester->execute(['--target-dir' => $this->target]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('Nothing was written.', $this->display($tester));
        self::assertDirectoryDoesNotExist($this->target);
    }

    public function testUsesTheDefaultDirectoryWithoutTargetDir(): void
    {
        $tester = $this->tester();

        $tester->execute([], ['interactive' => false]);

        self::assertDirectoryExists($this->fixture->path.'/default-backups/'.self::NAME);
    }

    public function testShowsTheWarningsOfThePlan(): void
    {
        $layout = StorageLayout::deployer($this->fixture->path, new ReleaseDirectory('42', $this->fixture->path.'/releases/42'), [], $this->fixture->path.'/shared', []);
        $tester = $this->tester(layout: $layout);

        $tester->execute(['--target-dir' => $this->fixture->path.'/releases/42/var/backups'], ['interactive' => false]);

        self::assertStringContainsString('[WARNING] The backup directory lies inside a Deployer release', $this->display($tester));
    }

    public function testReportsAFailureWithItsStepAndHint(): void
    {
        $tester = $this->tester(dumpFails: new BackupFailed('pg_dump failed with exit code 1: boom', 'Check the server.'));

        $status = $tester->execute(['--target-dir' => $this->target], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        $display = $this->display($tester);
        self::assertStringContainsString('[ERROR] Backup failed during "Database dump": pg_dump failed with exit code 1: boom', $display);
        self::assertStringContainsString('Check the server.', $display);
        self::assertStringContainsString('No backup was created. The database and the application files were not changed', $display);
    }

    public function testAFailedPlanDoesNotClaimACleanUp(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['--target-dir' => 'public/backups'], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('lies below public/', $this->display($tester));
        self::assertStringNotContainsString('No backup was created.', $this->display($tester));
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
        $tester = $this->tester(dumpFails: new \RuntimeException('disk full'));

        $tester->execute(['--target-dir' => $this->target], ['interactive' => false, 'verbosity' => $verbosity]);

        self::assertSame($shown, str_contains($tester->getDisplay(), 'RuntimeException: disk full'));
    }

    /**
     * The display on one line, without the table padding and the margins of wrapped boxes.
     */
    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s*\n\s*!?\s*|\s{2,}/', ' ', $tester->getDisplay());
    }

    private function tester(?\Throwable $dumpFails = null, ?StorageLayout $layout = null): CommandTester
    {
        $creator = new BackupCreator(
            new readonly class($dumpFails) implements DatabaseDumperInterface {
                public function __construct(private ?\Throwable $fails)
                {
                }

                #[\Override]
                public function target(): string
                {
                    return 'app on db:5432';
                }

                #[\Override]
                public function preflight(): string
                {
                    return 'pg_dump 18';
                }

                #[\Override]
                public function dump(string $targetFile): DatabaseDump
                {
                    if ($this->fails instanceof \Throwable) {
                        throw $this->fails;
                    }

                    file_put_contents($targetFile, 'dump');

                    return new DatabaseDump('18', 'pg_dump 18', ['DoctrineMigrations\Version1'], ['allocation' => 4]);
                }
            },
            new readonly class implements FileArchiverInterface {
                #[\Override]
                public function preflight(): void
                {
                }

                #[\Override]
                public function archive(FileComponentSource $source, string $archiveFile, string $checksumFile): ArchivedFiles
                {
                    if ('media' !== $source->component->value) {
                        return new ArchivedFiles(0, 0, 0);
                    }

                    file_put_contents($archiveFile, 'tar');
                    file_put_contents($checksumFile, 'media');

                    return new ArchivedFiles(1, 7, 0);
                }
            },
            new BackupSources($this->fixture->path.'/imports', $this->fixture->path.'/media', $this->fixture->path.'/geo', $this->fixture->path.'/reference'),
            new readonly class($layout ?? StorageLayout::standalone($this->fixture->path)) implements StorageLayoutDetectorInterface {
                public function __construct(private StorageLayout $layout)
                {
                }

                #[\Override]
                public function detect(): StorageLayout
                {
                    return $this->layout;
                }
            },
            new LockFactory(new InMemoryStore()),
            new MockClock('2026-11-20 10:30:05 UTC'),
            $this->fixture->path,
            'v0.3.0-test',
            'test',
        );

        return new CommandTester(new CreateBackupCommand($creator, $this->fixture->path.'/default-backups'));
    }
}
