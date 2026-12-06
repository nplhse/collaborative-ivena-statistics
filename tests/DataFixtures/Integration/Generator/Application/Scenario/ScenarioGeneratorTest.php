<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Integration\Generator\Application\Scenario;

use App\Allocation\Domain\Entity\Hospital;
use App\DataFixtures\Generator\Application\Scenario\ScenarioCatalog;
use App\DataFixtures\Generator\Application\Scenario\ScenarioGenerator;
use App\DataFixtures\Generator\Application\Scenario\ScenarioHospitalResult;
use App\Tests\DataFixtures\Support\GeneratedDataQueries;
use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Scenarios only add rows, in their own imports (ADR 022), here over the data of the test preset `minimal`. Their
 * planning is tested in {@see ScenarioPlanTest}, the command in
 * {@see \App\Tests\DataFixtures\Functional\Command\GenerateScenarioCommandTest}.
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class ScenarioGeneratorTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use GeneratedDataQueries;
    use LoadsFixtureGroups;

    /** The generated period ends yesterday, on 2026-09-30. */
    private const string NOW = '2026-10-01 10:00:00';

    private const string LAST_DAY = '2026-09-30';

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::loadFixtureGroupsForTheClass(['allocations']);
    }

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::bootKernel();
    }

    public function testAScenarioAddsItsPlannedAllocationsInItsOwnImportAndLeavesTheBaseAlone(): void
    {
        $hospital = $this->activeHospital();
        $plan = $this->generator()->plan(ScenarioCatalog::get('icy-road'), $this->volume(), [$hospital], new \DateTimeImmutable('2026-01-14'), new \DateTimeImmutable(self::LAST_DAY), 'test');
        $base = $this->baseChecksum();

        $result = $this->apply('icy-road', '2026-01-14');

        self::assertSame($plan[0]->allocationCount(), $result->allocations);
        self::assertSame($result->allocations, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM allocation WHERE import_id = :id', ['id' => $result->importId]));
        self::assertSame($result->allocations, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM allocation_stats_projection WHERE import_id = :id', ['id' => $result->importId]), 'the overlay goes through the projection');
        self::assertSame($base, $this->baseChecksum(), 'base allocations are left alone');
        // The overlay is uploaded after its day, and the KPIs of that day count it.
        $uploadDay = (string) $this->connection()->fetchOne('SELECT CAST(created_at AS date) FROM import WHERE id = :id', ['id' => $result->importId]);
        self::assertContains($uploadDay, ['2026-01-15', '2026-01-16', '2026-01-17']);
        self::assertSame(
            (int) $this->connection()->fetchOne('SELECT SUM(row_count) FROM import WHERE CAST(created_at AS date) = :day', ['day' => $uploadDay]),
            (int) $this->connection()->fetchOne('SELECT records_total FROM kpi_daily WHERE hospital_id IS NULL AND date = :day', ['day' => $uploadDay]),
        );
    }

    public function testAFluWaveFlagsAllocationsAsClosedOnlyDuringItsClosures(): void
    {
        $flu = $this->apply('flu-wave', '2026-02-02');

        self::assertGreaterThan(0, $flu->closures, 'extra closures in its own import');
        self::assertSame(0, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM allocation a WHERE a.import_id = :id AND a.department_was_closed
             AND NOT EXISTS (SELECT 1 FROM closure_interval c WHERE c.hospital_id = a.hospital_id AND c.department_id = a.department_id AND a.created_at >= c.starts_at AND a.created_at < c.ends_at)',
            ['id' => $flu->importId],
        ));
    }

    public function testAnMciBringsUrgentPatientsWithinNinetyMinutes(): void
    {
        $base = $this->baseChecksum();

        $mci = $this->apply('mci', '2026-03-05');

        $patients = $this->connection()->fetchAssociative(
            'SELECT COUNT(*) AS patients, COUNT(DISTINCT mci_id) AS ids, bool_and(urgency = 1 AND requires_resus AND is_with_physician) AS urgent,
                    EXTRACT(EPOCH FROM MAX(created_at) - MIN(created_at)) / 60 AS minutes
             FROM mci_case WHERE import_id = :id',
            ['id' => $mci->importId],
        );
        self::assertIsArray($patients);
        self::assertGreaterThanOrEqual(8, (int) $patients['patients'], 'a single hospital gets every patient');
        self::assertSame(1, (int) $patients['ids'], 'one MCI id');
        self::assertTrue((bool) $patients['urgent'], 'urgency 1, resuscitation room and physician');
        self::assertLessThanOrEqual(90, (float) $patients['minutes']);
        self::assertSame($base, $this->baseChecksum(), 'base allocations are left alone');
    }

    /**
     * Applies a scenario to the hospital with the most allocations.
     */
    private function apply(string $scenario, string $day): ScenarioHospitalResult
    {
        [$result] = $this->generator()->apply(ScenarioCatalog::get($scenario), $this->volume(), [$this->activeHospital()], new \DateTimeImmutable($day), new \DateTimeImmutable(self::LAST_DAY), 'test');

        return $result;
    }

    private function activeHospital(): Hospital
    {
        return $this->hospital((int) $this->connection()->fetchOne('SELECT hospital_id FROM allocation GROUP BY hospital_id ORDER BY COUNT(*) DESC LIMIT 1'));
    }

    private function baseChecksum(): string
    {
        return (string) $this->connection()->fetchOne(
            "SELECT md5(string_agg(concat_ws('|', a.id, a.created_at, a.department_was_closed), ',' ORDER BY a.id))
             FROM allocation a JOIN import i ON i.id = a.import_id WHERE i.file_path NOT LIKE 'synthetic/scenario/%'",
        );
    }

    private function generator(): ScenarioGenerator
    {
        /** @var ScenarioGenerator $generator */
        $generator = self::getContainer()->get(ScenarioGenerator::class);

        return $generator;
    }
}
