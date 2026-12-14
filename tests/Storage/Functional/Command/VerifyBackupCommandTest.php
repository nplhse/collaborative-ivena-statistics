<?php

declare(strict_types=1);

namespace App\Tests\Storage\Functional\Command;

use App\Storage\Application\Contract\ArchiveReaderInterface;
use App\Storage\Application\Contract\DumpReaderInterface;
use App\Tests\Support\Storage\BackupDirectoryBuilder;
use App\Tests\Support\Storage\StorageFixtureDirectory;
use App\Tests\Support\Storage\StubBackupReaders;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The command wiring with replaced readers; the readers and the checks have tests of their own, the unit
 * VerifyBackupCommandTest the output for warnings and problems.
 */
final class VerifyBackupCommandTest extends KernelTestCase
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

    public function testConfirmsAnIntactBackup(): void
    {
        $backup = BackupDirectoryBuilder::write($this->fixture->path);
        $tester = $this->tester();

        $status = $tester->execute(['backup' => $backup]);

        self::assertSame(Command::SUCCESS, $status);
        $display = $tester->getDisplay();
        self::assertStringContainsString('✔ media: 2 files (10 B) match their checksums', $display);
        self::assertStringContainsString('[OK] Backup '.BackupDirectoryBuilder::NAME.' is complete and readable.', $display);
    }

    private function tester(): CommandTester
    {
        $kernel = self::bootKernel();
        self::getContainer()->set(DumpReaderInterface::class, StubBackupReaders::dumpReader());
        self::getContainer()->set(ArchiveReaderInterface::class, StubBackupReaders::archiveReader());

        return new CommandTester(new Application($kernel)->find('app:backup:verify'));
    }
}
