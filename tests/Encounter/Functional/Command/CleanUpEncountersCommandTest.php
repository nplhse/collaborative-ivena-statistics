<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Functional\Command;

use App\Allocation\Domain\Entity\Hospital;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\MatchingDataFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The operator command of the encounter cleanup (#1300): visit A at 10:05 and one encounter without record. The
 * cleanup rules are covered by tests/Encounter/Integration/Infrastructure/Cleanup/EncounterCleanupTest.
 */
#[ResetDatabase]
final class CleanUpEncountersCommandTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use Factories;
    use MatchingDataFixtures;

    private Hospital $hospital;

    private int $encounterA;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->encounterHospital();
        $this->encounterA = $this->visitAt($this->hospital, $this->encounterImport($this->hospital, 'ED'), '10:05');
        $this->connection()->executeStatement(
            "INSERT INTO encounter (hospital_id, key_generation, case_key, anchor_at, age, sex, created_at) VALUES (?, 1, ?, '2026-10-12 12:00:00', 40, 'F', '2026-10-12 12:00:00')",
            [$this->hospital->getId(), hash('sha256', 'empty')],
        );
    }

    public function testTheCommandRemovesTheEncountersWithoutRecordsOfTheHospital(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['--hospital' => (string) $this->hospital->getId(), '--apply' => true]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Removed the encounters without clinical records.', $tester->getDisplay());
        self::assertSame(
            [$this->encounterA],
            array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM encounter WHERE hospital_id = ? ORDER BY id', [$this->hospital->getId()])),
        );
    }

    public function testWithoutApplyNothingIsRemoved(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['--hospital' => (string) $this->hospital->getId()]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Dry run: would remove the encounters without clinical records of hospital', (string) preg_replace('/\s+(?:!\s+)?/', ' ', $tester->getDisplay()));
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM encounter WHERE hospital_id = ?', [$this->hospital->getId()]));
    }

    public function testANegativeHospitalIsRefused(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['--hospital' => '-1']);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM encounter WHERE hospital_id = ?', [$this->hospital->getId()]), 'Nothing is removed.');
    }

    private function tester(): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        return new CommandTester(new Application($kernel)->find('app:encounter:clean-up'));
    }

    private function connection(): Connection
    {
        return $this->encounterEntityManager()->getConnection();
    }
}
