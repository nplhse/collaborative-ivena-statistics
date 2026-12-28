<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Backup;

use App\Storage\Application\Backup\ArchivedFiles;
use App\Storage\Application\Backup\BackupCreator;
use App\Storage\Application\Backup\BackupFailed;
use App\Storage\Application\Backup\BackupPlan;
use App\Storage\Application\Backup\BackupSources;
use App\Storage\Application\Backup\BackupStep;
use App\Storage\Application\Backup\DatabaseDump;
use App\Storage\Application\Backup\FileComponentSource;
use App\Storage\Application\Contract\DatabaseDumperInterface;
use App\Storage\Application\Contract\FileArchiverInterface;
use App\Storage\Application\Contract\StorageLayoutDetectorInterface;
use App\Storage\Application\Layout\ReleaseDirectory;
use App\Storage\Application\Layout\StorageLayout;
use App\Tests\Support\Storage\StorageFixtureDirectory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class BackupCreatorTest extends TestCase
{
    private const string NAME = 'ivena-stats-full-20261120T103005Z';

    private StorageFixtureDirectory $fixture;

    private string $target;

    private LockFactory $lockFactory;

    private ?StorageLayout $layout = null;

    /** @var list<string> */
    private array $steps = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->fixture = new StorageFixtureDirectory();
        $this->target = $this->fixture->path.'/backups';
        $this->lockFactory = new LockFactory(new InMemoryStore());
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->fixture->remove();
    }

    public function testWritesTheBackupUnderItsFinalName(): void
    {
        $creator = $this->creator($this->dumper(), $this->archiver());
        $plan = $creator->plan($this->target);

        $manifest = $creator->create($plan, $this->quiet());

        self::assertSame(self::NAME, $manifest->id);
        self::assertDirectoryExists($this->target.'/'.self::NAME);
        self::assertDirectoryDoesNotExist($this->target.'/.'.self::NAME.'.partial');
    }

    public function testOnlyTheOwnerCanReadTheBackup(): void
    {
        $creator = $this->creator($this->dumper(), $this->archiver());
        $plan = $creator->plan($this->target);

        $creator->create($plan, $this->quiet());

        $directory = $this->target.'/'.self::NAME;
        self::assertSame(0o700, (int) fileperms($directory) & 0o777);
        self::assertSame(0o600, (int) fileperms($directory.'/manifest.json') & 0o777);
        self::assertSame(0o600, (int) fileperms($directory.'/database.dump') & 0o777);
    }

    public function testRecordsSizeAndChecksumOfEveryPayload(): void
    {
        $creator = $this->creator($this->dumper(), $this->archiver());
        $plan = $creator->plan($this->target);

        $manifest = $creator->create($plan, $this->quiet());

        self::assertSame([
            'database.dump' => ['bytes' => 4, 'sha256' => hash('sha256', 'dump')],
            'files/media.sha256' => ['bytes' => 5, 'sha256' => hash('sha256', 'media')],
            'files/media.tar.gz' => ['bytes' => 3, 'sha256' => hash('sha256', 'tar')],
        ], $manifest->payloads);
    }

    public function testWritesTheManifestWithoutLocalPaths(): void
    {
        $creator = $this->creator($this->dumper(), $this->archiver());
        $plan = $creator->plan($this->target);

        $manifest = $creator->create($plan, $this->quiet());

        $json = (string) file_get_contents($this->target.'/'.self::NAME.'/manifest.json');
        $data = json_decode($json, true, 16, \JSON_THROW_ON_ERROR);
        self::assertSame($manifest->toArray(), $data);
        self::assertSame('2026-11-20T10:30:05+00:00', $data['created_at']);
        self::assertSame(['version' => 'v0.3.0-test', 'environment' => 'test'], $data['application']);
        self::assertStringNotContainsString($this->fixture->path, $json);
    }

    public function testReportsEveryStepWithItsDetails(): void
    {
        $creator = $this->creator($this->dumper(), $this->archiver());
        $plan = $creator->plan($this->target);

        $creator->create($plan, $this->recordSteps());

        self::assertSame([
            'preflight',
            'preflight: pg_dump 18',
            'database',
            'database: 2 tables, 5 rows',
            'files',
            'files: imports: 0 files, 0 bytes (directory does not exist)',
            'files: media: 1 files, 7 bytes, 1 symbolic link(s) skipped',
            'files: geo: 0 files, 0 bytes',
            'files: reference: 0 files, 0 bytes',
            'checksums',
            'checksums: 3 payload file(s)',
            'completion',
            'completion: '.$this->target.'/'.self::NAME,
        ], $this->steps);
    }

    public function testAFailedRunRemovesOnlyItsOwnPartialDirectory(): void
    {
        $this->fixture->file('backups/ivena-stats-full-20261101T000000Z/manifest.json', 10);
        $creator = $this->creator($this->dumper(), $this->archiver(failOnMedia: true));
        $plan = $creator->plan($this->target);

        $failure = $this->failure($creator, $plan);

        self::assertSame(BackupStep::Files, $failure->step);
        self::assertSame('media cannot be read.', $failure->getMessage());
        self::assertSame(['ivena-stats-full-20261101T000000Z'], array_values(array_diff((array) scandir($this->target), ['.', '..'])));
    }

    public function testAnUnexpectedErrorBecomesAFailureOfItsStep(): void
    {
        $creator = $this->creator($this->dumper(unexpected: true), $this->archiver());
        $plan = $creator->plan($this->target);

        $failure = $this->failure($creator, $plan);

        self::assertSame(BackupStep::Database, $failure->step);
        self::assertSame('Unexpected error: disk full', $failure->getMessage());
        self::assertInstanceOf(\RuntimeException::class, $failure->getPrevious());
        self::assertSame([], array_values(array_diff((array) scandir($this->target), ['.', '..'])));
    }

    public function testNeverOverwritesAnExistingBackup(): void
    {
        $this->fixture->file('backups/'.self::NAME.'/manifest.json', 10);
        $creator = $this->creator($this->dumper(), $this->archiver());
        $plan = $creator->plan($this->target);

        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessageIsOrContains('already exists');

        $creator->create($plan, $this->quiet());
    }

    public function testRefusesWhileAnUnfinishedBackupIsInTheWay(): void
    {
        $this->fixture->directory('backups/.'.self::NAME.'.partial');
        $creator = $this->creator($this->dumper(), $this->archiver());
        $plan = $creator->plan($this->target);

        $failure = $this->failure($creator, $plan);

        self::assertSame(BackupStep::Preflight, $failure->step);
        self::assertStringContainsString('unfinished backup', $failure->getMessage());
        self::assertDirectoryExists($this->target.'/.'.self::NAME.'.partial');
    }

    public function testNamesTheOptionForAnotherDirectoryWhenTheTargetIsNotWritable(): void
    {
        $this->fixture->directory('backups');
        chmod($this->target, 0o500);
        $creator = $this->creator($this->dumper(), $this->archiver());
        $plan = $creator->plan($this->target);

        try {
            $failure = $this->failure($creator, $plan);
        } finally {
            chmod($this->target, 0o700);
        }

        self::assertSame(BackupStep::Preflight, $failure->step);
        self::assertSame('The backup directory '.$this->target.' is not writable.', $failure->getMessage());
        self::assertStringContainsString('--output-dir', (string) $failure->hint);
    }

    public function testRefusesWhileAnotherBackupOrRestoreHoldsTheLock(): void
    {
        $lock = $this->lockFactory->createLock(BackupCreator::LOCK);
        $lock->acquire();
        $creator = $this->creator($this->dumper(), $this->archiver());
        $plan = $creator->plan($this->target);

        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessageIsOrContains('Another backup or restore is running.');

        $creator->create($plan, $this->quiet());
    }

    public function testRefusesATargetBelowThePublicDirectory(): void
    {
        $creator = $this->creator($this->dumper(), $this->archiver());

        $this->expectException(BackupFailed::class);
        $this->expectExceptionMessageIsOrContains('lies below public/');

        $creator->plan('public/backups');
    }

    public function testResolvesARelativeTargetAgainstTheProjectDirectory(): void
    {
        $creator = $this->creator($this->dumper(), $this->archiver());

        $plan = $creator->plan('var/backups');

        self::assertSame($this->fixture->path.'/var/backups', $plan->targetDirectory);
        self::assertSame($this->fixture->path.'/var/backups/'.self::NAME, $plan->backupDirectory);
        self::assertSame('app on db:5432', $plan->database);
        self::assertSame([], $plan->warnings);
    }

    public function testWarnsWhenTheTargetLiesInsideADeployerRelease(): void
    {
        $this->layout = StorageLayout::deployer(
            $this->fixture->path,
            new ReleaseDirectory('42', $this->fixture->path.'/releases/42'),
            [],
            $this->fixture->path.'/shared',
            [],
        );
        $creator = $this->creator($this->dumper(), $this->archiver());

        $plan = $creator->plan($this->fixture->path.'/releases/42/var/backups');

        self::assertCount(1, $plan->warnings);
        self::assertStringContainsString('inside a Deployer release', $plan->warnings[0]);
    }

    private function failure(BackupCreator $creator, BackupPlan $plan): BackupFailed
    {
        try {
            $creator->create($plan, $this->quiet());
        } catch (BackupFailed $failure) {
            return $failure;
        }

        self::fail('The backup should have failed.');
    }

    /**
     * @return \Closure(BackupStep, string): void
     */
    private function quiet(): \Closure
    {
        return static function (): void {
        };
    }

    /**
     * Records each step, with its detail when there is one, in $this->steps.
     *
     * @return \Closure(BackupStep, string): void
     */
    private function recordSteps(): \Closure
    {
        return function (BackupStep $step, string $detail): void {
            $this->steps[] = $step->value.('' === $detail ? '' : ': '.$detail);
        };
    }

    private function creator(DatabaseDumperInterface $dumper, FileArchiverInterface $archiver): BackupCreator
    {
        $layout = $this->layout ?? StorageLayout::standalone($this->fixture->path);

        return new BackupCreator(
            $dumper,
            $archiver,
            new BackupSources($this->fixture->path.'/imports', $this->fixture->path.'/media', $this->fixture->path.'/geo', $this->fixture->path.'/reference'),
            new readonly class($layout) implements StorageLayoutDetectorInterface {
                public function __construct(private StorageLayout $layout)
                {
                }

                #[\Override]
                public function detect(): StorageLayout
                {
                    return $this->layout;
                }
            },
            $this->lockFactory,
            new MockClock('2026-11-20 10:30:05 UTC'),
            $this->fixture->path,
            'v0.3.0-test',
            'test',
        );
    }

    private function dumper(bool $unexpected = false): DatabaseDumperInterface
    {
        return new readonly class($unexpected) implements DatabaseDumperInterface {
            public function __construct(private bool $unexpected)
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
                if ($this->unexpected) {
                    throw new \RuntimeException('disk full');
                }

                file_put_contents($targetFile, 'dump');

                return new DatabaseDump('18', 'pg_dump 18', ['DoctrineMigrations\Version1'], ['allocation' => 3, 'import' => 2]);
            }
        };
    }

    /**
     * Imports are missing, media has one file (and one skipped link), geo and reference are empty.
     */
    private function archiver(bool $failOnMedia = false): FileArchiverInterface
    {
        return new readonly class($failOnMedia) implements FileArchiverInterface {
            public function __construct(private bool $failOnMedia)
            {
            }

            #[\Override]
            public function preflight(): void
            {
            }

            #[\Override]
            public function archive(FileComponentSource $source, string $archiveFile, string $checksumFile): ArchivedFiles
            {
                if ('imports' === $source->component->value) {
                    return new ArchivedFiles(0, 0, 0, sourceMissing: true);
                }
                if ('media' !== $source->component->value) {
                    return new ArchivedFiles(0, 0, 0);
                }
                if ($this->failOnMedia) {
                    throw new BackupFailed('media cannot be read.');
                }

                file_put_contents($archiveFile, 'tar');
                file_put_contents($checksumFile, 'media');

                return new ArchivedFiles(1, 7, 1);
            }
        };
    }
}
