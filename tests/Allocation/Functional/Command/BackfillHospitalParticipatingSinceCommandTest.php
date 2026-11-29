<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Command;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\UI\Console\Command\BackfillHospitalParticipatingSinceCommand;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Allocation\Support\SeedsParticipatingSinceHistory;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The report of the command. Which date a hospital gets is tested in HospitalParticipatingSinceBackfillServiceTest.
 */
#[ResetDatabase]
final class BackfillHospitalParticipatingSinceCommandTest extends KernelTestCase
{
    use Factories;
    use SeedsParticipatingSinceHistory;

    private Hospital $hospital;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->participatingHospitalWithoutSince('Audit Klinik');
        $this->hospitalAudit($this->hospital, 'update', ['isParticipating' => ['old' => false, 'new' => true]], '2026-04-02 11:30:00');
    }

    public function testADryRunReportsWhatWouldChange(): void
    {
        $tester = $this->tester();

        $status = $tester->execute([]);

        $display = $tester->getDisplay();
        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString("Hospital #{$this->hospital->getId()} – Audit Klinik\nSource:\naudit_log\nReconstructed participatingSince:\n2026-04-02 11:30\nAction:\nwould update", $display);
        self::assertMatchesRegularExpression('/Hospitals would be changed +1 /', $display);
        self::assertNull($this->storedParticipatingSince($this->hospital));
    }

    public function testApplyReportsTheUpdatedHospitals(): void
    {
        $tester = $this->tester();

        $status = $tester->execute(['--apply' => true]);

        $display = $tester->getDisplay();
        self::assertSame(Command::SUCCESS, $status);
        self::assertStringContainsString("Action:\nupdated", $display);
        self::assertStringContainsString('Updated 1 hospital(s).', $display);
        self::assertSame('2026-04-02 11:30:00', $this->storedParticipatingSince($this->hospital));
    }

    public function testTheReportCountsTheHospitalsPerSource(): void
    {
        $imported = $this->participatingHospitalWithoutSince('Import Klinik');
        ImportFactory::createOne(['hospital' => $imported, 'createdBy' => UserFactory::createOne(), 'status' => ImportStatus::COMPLETED, 'createdAt' => new \DateTimeImmutable('2022-09-03 14:45:00')]);
        $this->participatingHospitalWithoutSince('Empty Klinik');
        $tester = $this->tester();

        $tester->execute([]);

        $display = $tester->getDisplay();
        self::assertStringContainsString("Import Klinik\nSource:\nfirst successful import\nReconstructed participatingSince:\n2022-09-03 14:45", $display);
        self::assertStringContainsString("Empty Klinik\nSource:\nnone\nAction:\nno change", $display);
        self::assertMatchesRegularExpression('/From audit_log +1 /', $display);
        self::assertMatchesRegularExpression('/From first successful import +1 /', $display);
        self::assertMatchesRegularExpression('/No historical information found +1 /', $display);
        self::assertMatchesRegularExpression('/Hospitals would be changed +2 /', $display);
    }

    public function testApplyWinsOverDryRun(): void
    {
        $tester = $this->tester();

        $tester->execute(['--apply' => true, '--dry-run' => true]);

        self::assertStringContainsString('--apply takes precedence', $tester->getDisplay());
        self::assertSame('2026-04-02 11:30:00', $this->storedParticipatingSince($this->hospital));
    }

    private function tester(): CommandTester
    {
        return new CommandTester(self::getContainer()->get(BackfillHospitalParticipatingSinceCommand::class));
    }
}
