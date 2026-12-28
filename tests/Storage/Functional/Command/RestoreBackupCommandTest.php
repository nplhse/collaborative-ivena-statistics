<?php

declare(strict_types=1);

namespace App\Tests\Storage\Functional\Command;

use App\Storage\Application\Backup\BackupSources;
use App\Storage\Application\Contract\ArchiveExtractorInterface;
use App\Storage\Application\Contract\ArchiveReaderInterface;
use App\Storage\Application\Contract\DatabaseRestorerInterface;
use App\Storage\Application\Contract\DumpReaderInterface;
use App\Storage\Application\Contract\MigrationCatalogInterface;
use App\Tests\Support\Storage\BackupDirectoryBuilder;
use App\Tests\Support\Storage\InMemoryDatabaseRestorer;
use App\Tests\Support\Storage\StorageFixtureDirectory;
use App\Tests\Support\Storage\StubBackupReaders;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The command wiring with an in-memory database and placeholder archives; BackupRestorerTest covers the flow, the unit
 * RestoreBackupCommandTest the questions, failures and output.
 */
final class RestoreBackupCommandTest extends KernelTestCase
{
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
        parent::tearDown();
    }

    public function testRestoresABackupUnattended(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['backup' => $this->backup, '--apply' => true], ['interactive' => false]);

        self::assertSame(Command::SUCCESS, $status);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('[OK] Backup '.BackupDirectoryBuilder::NAME.' restored.', $display);
        self::assertStringContainsString('✔ Removed '.$this->fixture->path.'/app/media.pre-restore-', $display);
        self::assertFileExists($this->fixture->path.'/app/media/a.txt');
    }

    private function tester(): CommandTester
    {
        $kernel = self::bootKernel();
        $container = self::getContainer();
        $app = $this->fixture->path.'/app';

        $container->set(DatabaseRestorerInterface::class, $this->database);
        $container->set(ArchiveExtractorInterface::class, StubBackupReaders::extractor());
        $container->set(DumpReaderInterface::class, StubBackupReaders::dumpReader());
        $container->set(ArchiveReaderInterface::class, StubBackupReaders::archiveReader());
        $container->set(BackupSources::class, new BackupSources($app.'/imports', $app.'/media', $app.'/geo', $app.'/reference'));
        $container->set(MigrationCatalogInterface::class, new readonly class implements MigrationCatalogInterface {
            #[\Override]
            public function available(): array
            {
                return ['DoctrineMigrations\Version20260101000000', 'DoctrineMigrations\Version20261119220659'];
            }

            #[\Override]
            public function namespaces(): array
            {
                return ['DoctrineMigrations'];
            }
        });

        return new CommandTester(new Application($kernel)->find('app:backup:restore'));
    }
}
