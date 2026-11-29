<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\UI\Console\Command;

use App\Storage\Application\Backup\BackupLocator;
use App\Storage\UI\Console\Command\VerifyBackupCommand;
use App\Tests\Support\Storage\BackupDirectoryBuilder;
use App\Tests\Support\Storage\StorageFixtureDirectory;
use App\Tests\Support\Storage\StubBackupReaders;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Exit codes and output of `app:backup:verify` on a real BackupVerifier with placeholder readers. Which problems and
 * warnings a backup has is in BackupVerifierTest; the functional VerifyBackupCommandTest runs the wired command.
 */
#[CoversClass(VerifyBackupCommand::class)]
final class VerifyBackupCommandTest extends TestCase
{
    private StorageFixtureDirectory $fixture;

    private string $backup;

    #[\Override]
    protected function setUp(): void
    {
        $this->fixture = new StorageFixtureDirectory();
        $this->backup = BackupDirectoryBuilder::write($this->fixture->path);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->fixture->remove();
    }

    public function testShowsEveryStepAndConfirmsAnIntactBackup(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['backup' => $this->backup]);

        self::assertSame(Command::SUCCESS, $status);
        $display = $this->display($tester);
        self::assertStringContainsString('Backup '.$this->backup, $display);
        self::assertStringContainsString('Payload checksums', $display);
        self::assertStringContainsString('✔ media: 2 files (10 B) match their checksums', $display);
        self::assertStringContainsString('[OK] Backup '.BackupDirectoryBuilder::NAME.' is complete and readable.', $display);
    }

    public function testShowsWarningsButStillConfirmsTheBackup(): void
    {
        file_put_contents($this->backup.'/notes.txt', 'mine');
        $tester = $this->tester();

        $status = $tester->execute(['backup' => $this->backup]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString('[WARNING] notes.txt is not part of the backup and is ignored.', $this->display($tester));
    }

    public function testNamesOneProblemAndFails(): void
    {
        unlink($this->backup.'/files/media.sha256');
        $tester = $this->tester();

        $status = $tester->execute(['backup' => $this->backup]);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('[ERROR] Backup '.BackupDirectoryBuilder::NAME.' has 1 problem and must not be used for a restore: - files/media.sha256 is missing.', $this->display($tester));
    }

    public function testListsEveryProblemAndMarksTheFailedChecks(): void
    {
        file_put_contents($this->backup.'/database.dump', 'dumX');
        unlink($this->backup.'/files/media.sha256');
        $tester = $this->tester();

        $status = $tester->execute(['backup' => $this->backup]);

        self::assertSame(Command::FAILURE, $status);
        $display = $this->display($tester);
        self::assertStringContainsString('✘ database.dump does not match its SHA-256 checksum.', $display);
        self::assertStringContainsString('has 2 problems and must not be used for a restore: - database.dump does not match its SHA-256 checksum. - files/media.sha256 is missing.', $display);
    }

    public function testExplainsABackupThatCannotBeVerified(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['backup' => 'nothing']);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('[ERROR] The backup cannot be verified: The backup nothing does not exist. Give a backup directory, or the name of a backup in', $this->display($tester));
    }

    /**
     * The display on one line, without the table padding and the margins of wrapped boxes.
     */
    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s*\n\s*!?\s*|\s{2,}/', ' ', $tester->getDisplay());
    }

    private function tester(): CommandTester
    {
        return new CommandTester(new VerifyBackupCommand(new BackupLocator($this->fixture->path, $this->fixture->path), StubBackupReaders::verifier()));
    }
}
