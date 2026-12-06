<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Integration\Generator\Application\Scenario;

use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Presets lay their scenarios over the data (#865). One `medium` load. Where the scenarios go is tested in
 * {@see \App\Tests\DataFixtures\Unit\Generator\Application\Scenario\PresetScenarioPlannerTest}.
 */
#[ResetDatabase]
final class PresetScenarioTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use LoadsFixtureGroups;

    /** The generated period ends yesterday, on 2026-02-28. */
    private const string NOW = '2026-03-01 10:00:00';

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        // The preset is read when the kernel boots; `minimal` has no scenarios.
        $_ENV['FIXTURES_PROFILE'] = $_SERVER['FIXTURES_PROFILE'] = 'medium';
        self::bootKernel();
    }

    #[\Override]
    protected function tearDown(): void
    {
        unset($_ENV['FIXTURES_PROFILE'], $_SERVER['FIXTURES_PROFILE']);
        parent::tearDown();
    }

    public function testTheMediumPresetSpreadsAnMciOverSeveralHospitals(): void
    {
        $this->loadFixtureGroups(['allocations']);

        $mci = $this->connection()->fetchAssociative(
            "SELECT COUNT(DISTINCT m.hospital_id) AS hospitals, COUNT(DISTINCT m.mci_id) AS ids, COUNT(*) AS patients
             FROM mci_case m JOIN import i ON i.id = m.import_id WHERE i.file_path LIKE 'synthetic/scenario/mci/%'",
        );
        self::assertIsArray($mci);
        self::assertGreaterThanOrEqual(2, (int) $mci['hospitals'], 'the MCI takes several hospitals');
        self::assertLessThanOrEqual(4, (int) $mci['hospitals']);
        self::assertSame(1, (int) $mci['ids'], 'one incident');
        self::assertGreaterThanOrEqual(8, (int) $mci['patients']);
        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM import WHERE file_path LIKE 'synthetic/scenario/%' AND file_path NOT LIKE 'synthetic/scenario/mci/%'"), 'medium has only the MCI');

        // Scenario rows are in the projection and the KPIs like base data.
        self::assertSame(
            (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM allocation'),
            (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM allocation_stats_projection'),
        );
        self::assertSame(
            (int) $this->connection()->fetchOne('SELECT SUM(row_count) FROM import'),
            (int) $this->connection()->fetchOne('SELECT SUM(records_total) FROM kpi_daily WHERE hospital_id IS NULL'),
        );
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
