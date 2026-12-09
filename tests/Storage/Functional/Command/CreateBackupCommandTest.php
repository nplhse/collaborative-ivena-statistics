<?php

declare(strict_types=1);

namespace App\Tests\Storage\Functional\Command;

use App\Storage\Application\Backup\ArchivedFiles;
use App\Storage\Application\Backup\BackupSources;
use App\Storage\Application\Backup\DatabaseDump;
use App\Storage\Application\Backup\FileComponentSource;
use App\Storage\Application\Contract\DatabaseDumperInterface;
use App\Storage\Application\Contract\FileArchiverInterface;
use App\Tests\Support\Storage\StorageFixtureDirectory;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The command wiring with replaced dump and archive tools and source directories in a fixture directory; the tools
 * have tests of their own. Questions, failures and output are in the unit CreateBackupCommandTest.
 */
final class CreateBackupCommandTest extends KernelTestCase
{
    private StorageFixtureDirectory $fixture;

    #[\Override]
    protected function setUp(): void
    {
        $this->fixture = new StorageFixtureDirectory();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->fixture->remove();
        parent::tearDown();
    }

    public function testCreatesABackupUnattended(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['--output-dir' => $this->fixture->path.'/backups'], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        $display = $tester->getDisplay();
        self::assertStringContainsString($this->fixture->path.'/app/imports (without pending)', $display);
        self::assertStringContainsString('✔ 1 tables, 4 rows', $display);
        self::assertStringContainsString('[OK] Backup ivena-stats-full-', $display);
        $backups = glob($this->fixture->path.'/backups/ivena-stats-full-*/manifest.json');
        self::assertIsArray($backups);
        self::assertCount(1, $backups);
    }

    private function tester(): CommandTester
    {
        $kernel = self::bootKernel();
        $container = self::getContainer();
        $app = $this->fixture->path.'/app';

        // Keeps the run away from the project's own var/ directories.
        $container->set(BackupSources::class, new BackupSources($app.'/imports', $app.'/media', $app.'/geo', $app.'/reference'));
        $container->set(DatabaseDumperInterface::class, new readonly class implements DatabaseDumperInterface {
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
                file_put_contents($targetFile, 'dump');

                return new DatabaseDump('18', 'pg_dump 18', ['DoctrineMigrations\Version1'], ['allocation' => 4]);
            }
        });
        $container->set(FileArchiverInterface::class, new readonly class implements FileArchiverInterface {
            #[\Override]
            public function preflight(): void
            {
            }

            #[\Override]
            public function archive(FileComponentSource $source, string $archiveFile, string $checksumFile): ArchivedFiles
            {
                return new ArchivedFiles(0, 0, 0);
            }
        });

        return new CommandTester(new Application($kernel)->find('app:backup:create'));
    }
}
