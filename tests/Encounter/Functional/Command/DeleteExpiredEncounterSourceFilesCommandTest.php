<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Command;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Tests\Support\Encounter\EncounterImportRunner;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Encounter\TestVisitFileBuilder;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Manual run of the encounter upload file retention (#1049): the console wiring of the options and the output.
 * Which files are selected and what a deletion keeps is tested in
 * tests/Encounter/Integration/Application/Import/EncounterSourceFileRetentionTest.
 *
 * Moved/covered: "a second run finds nothing" → EncounterSourceFileRetentionTest::testADeletedFileIsNotSelectedAgain
 * (the message without expired files stays here as testWithoutExpiredFilesTheRunSaysSo).
 */
#[ResetDatabase]
final class DeleteExpiredEncounterSourceFilesCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use EncounterImportRunner;
    use EncounterTestFixtures;
    use Factories;

    private Hospital $hospital;

    private User $uploader;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-10-01 10:00:00');
        $this->hospital = $this->hospital($this->user());
        $this->uploader = $this->user();
        $this->encounterGrant($this->hospital, $this->uploader, [EncounterGrantAction::Upload]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeEncounterFiles();
        parent::tearDown();
    }

    public function testWithoutApplyTheExpiredFileIsListedAndNothingIsDeleted(): void
    {
        $importId = $this->expiredUpload();
        $tester = $this->tester();

        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertMatchesRegularExpression('/'.$importId.'\s+would delete/', $tester->getDisplay());
        self::assertTrue($this->sourceFileExists($importId));
    }

    public function testTheRunDeletesTheExpiredFileAndReportsIt(): void
    {
        $importId = $this->expiredUpload();
        $tester = $this->tester();

        $exitCode = $tester->execute(['--apply' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertMatchesRegularExpression('/'.$importId.'\s+deleted/', $tester->getDisplay());
        self::assertFalse($this->sourceFileExists($importId));
    }

    public function testWithoutExpiredFilesTheRunSaysSo(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['--apply' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('No encounter upload file is past the retention period.', $tester->getDisplay());
    }

    /** Uploaded on 1 October; on 1 November the file is past the 30 days of the test environment. */
    private function expiredUpload(): int
    {
        $importId = $this->uploadEncounterFile($this->hospital, $this->uploader, TestVisitFileBuilder::create()->visit('a', '2026-09-30T08:15')->build(), 'expired');
        self::mockTime('2026-11-01 10:00:00');

        return $importId;
    }

    private function tester(): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        return new CommandTester(new Application($kernel)->find('app:encounter:delete-expired-source-files'));
    }
}
