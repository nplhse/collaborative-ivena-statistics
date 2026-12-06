<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Integration\Allocation;

use App\Allocation\Domain\Entity\Hospital;
use App\DataFixtures\Allocation\SyntheticAllocationGenerator;
use App\DataFixtures\FixtureVolumeResolver;
use App\DataFixtures\Generator\Application\HospitalProfile;
use App\DataFixtures\Generator\Application\HospitalProfileResolver;
use App\Statistics\ClosureAnalytics\Infrastructure\Projection\ClosureAnalysisRebuilder;
use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The full load of the test preset `minimal` (group `allocations`), loaded once for the class.
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class SyntheticAllocationGeneratorTest extends KernelTestCase
{
    use LoadsFixtureGroups;
    use ClockSensitiveTrait;

    /**
     * Half past midnight in Berlin is still the previous day in UTC, so a load that took "yesterday" from the
     * database clock would generate one day too many here (#917).
     */
    private const string NOW = '2026-10-29 00:30:00';

    /** Yesterday, the last generated day. */
    private const string LAST_DAY = '2026-10-28';

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::mockTime(self::now());
        self::loadFixtureGroupsForTheClass(['allocations']);
    }

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime(self::now());
        self::bootKernel();
    }

    public function testTwoRunsGiveTheSameDataByContent(): void
    {
        $first = $this->describe();

        // Run the generator again on the same catalog and participation. A fresh kernel, like a new
        // `make reset`: the lookup cache of the sampler must not carry anything over.
        $this->deleteGeneratedRows();
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var SyntheticAllocationGenerator $generator */
        $generator = self::getContainer()->get(SyntheticAllocationGenerator::class);
        $generator->generate();
        $second = $this->describe();

        self::assertNotSame([], $first['allocations']);
        // Per hospital first, so a difference names the hospital and the period.
        self::assertSame($first['summary'], $second['summary']);
        self::assertSame(md5(serialize($first)), md5(serialize($second)), 'same seed and period, same rows (database ids aside)');
    }

    public function testThePeriodEndsYesterday(): void
    {
        self::assertStringStartsWith(self::LAST_DAY, (string) $this->connection()->fetchOne('SELECT MAX(created_at) FROM allocation'));
    }

    public function testMciCasesLieInTheMonthOfTheirImport(): void
    {
        /** @var list<array{mci_id: string, created_at: string, arrival_at: string, import_name: string}> $cases */
        $cases = $this->connection()->fetchAllAssociative(
            'SELECT m.mci_id, m.created_at, m.arrival_at, i.name AS import_name
             FROM mci_case m INNER JOIN import i ON i.id = m.import_id',
        );

        foreach ($cases as $case) {
            $month = substr($case['created_at'], 0, 7);
            self::assertStringEndsWith($month, $case['import_name'], $case['mci_id']);
            self::assertStringContainsString('-'.$month.'-', $case['mci_id']);
            self::assertGreaterThan($case['created_at'], $case['arrival_at']);
        }
    }

    public function testCathLabCasesGoOnlyToHospitalsWithACathLab(): void
    {
        $withCathlab = 0;
        foreach ($this->connection()->fetchAllKeyValue('SELECT hospital_id, COUNT(*) FILTER (WHERE requires_cathlab) FROM allocation GROUP BY hospital_id') as $hospitalId => $cathlab) {
            if ($this->profile((int) $hospitalId)->hasCathlab) {
                ++$withCathlab;
                continue;
            }
            self::assertSame(0, (int) $cathlab, \sprintf('hospital %d has no cath lab', $hospitalId));
        }

        self::assertGreaterThan(0, $withCathlab, 'the full-care hospital has a cath lab');
    }

    public function testAllocationsAndClosuresAreOnlyInOfferedDepartments(): void
    {
        $byHospital = [];
        foreach ($this->connection()->fetchAllAssociative(
            'SELECT a.hospital_id, d.name FROM allocation a JOIN department d ON d.id = a.department_id
             UNION SELECT c.hospital_id, d.name FROM closure_interval c JOIN department d ON d.id = c.department_id',
        ) as $row) {
            $byHospital[(int) $row['hospital_id']][] = (string) $row['name'];
        }

        $missing = 0;
        foreach ($byHospital as $hospitalId => $departments) {
            $profile = $this->profile($hospitalId);
            $missing += \count($profile->missingDepartments);
            self::assertSame([], array_values(array_intersect($departments, $profile->missingDepartments)), \sprintf('hospital %d: no allocation or closure in a department it does not offer', $hospitalId));
        }
        self::assertGreaterThan(0, $missing, 'some hospital lacks a department, so the check means something');
    }

    public function testNoHospitalGetsACodeItLacksTheCapabilityFor(): void
    {
        foreach ($this->connection()->fetchAllAssociative('SELECT DISTINCT a.hospital_id, n.code FROM allocation a JOIN indication_normalized n ON n.id = a.indication_normalized_id') as $row) {
            foreach ($this->profile((int) $row['hospital_id'])->blockedIndications as $prefix) {
                self::assertStringStartsNotWith($prefix, str_pad((string) $row['code'], 3, '0', \STR_PAD_LEFT), \sprintf('hospital %d lacks the capability for %s', $row['hospital_id'], $row['code']));
            }
        }
    }

    /**
     * An allocation is flagged exactly when its department has a closure interval at its time.
     */
    public function testAnAllocationIsFlaggedClosedExactlyDuringAClosure(): void
    {
        $rows = $this->connection()->fetchAssociative(
            'SELECT COUNT(*) FILTER (WHERE a.department_was_closed AND c.id IS NULL) AS flagged_without_closure,
                    COUNT(*) FILTER (WHERE NOT a.department_was_closed AND c.id IS NOT NULL) AS closure_without_flag,
                    COUNT(*) FILTER (WHERE a.department_was_closed) AS flagged
             FROM allocation a
             LEFT JOIN LATERAL (
                 SELECT ci.id FROM closure_interval ci
                 WHERE ci.hospital_id = a.hospital_id AND ci.department_id = a.department_id
                   AND a.created_at >= ci.starts_at AND a.created_at < ci.ends_at
                 LIMIT 1
             ) c ON true',
        );

        self::assertIsArray($rows);
        self::assertSame(0, (int) $rows['flagged_without_closure']);
        self::assertSame(0, (int) $rows['closure_without_flag']);
        self::assertGreaterThan(0, (int) $rows['flagged'], 'some allocations reach a closed department');
    }

    /**
     * Every import has an export period and a data coverage, and the projection has rows, as after an upload.
     */
    public function testEveryImportIsProcessedLikeAnUpload(): void
    {
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM import WHERE export_starts_at IS NULL OR data_coverage IS NULL'));
        self::assertGreaterThan(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM allocation_stats_projection'));
    }

    public function testTheClosureAnalysisFindsAllThreeEventTypes(): void
    {
        /** @var ClosureAnalysisRebuilder $analysis */
        $analysis = self::getContainer()->get(ClosureAnalysisRebuilder::class);

        $analysis->rebuild();

        self::assertSame(['cluster', 'single', 'source_group'], $this->connection()->fetchFirstColumn('SELECT DISTINCT event_type FROM closure_event ORDER BY event_type'));
    }

    /**
     * @return array{summary: list<array<string, mixed>>, allocations: list<array<string, mixed>>, closures: list<array<string, mixed>>, mci: list<array<string, mixed>>}
     */
    private function describe(): array
    {
        $connection = $this->connection();

        // Public ids of the synthetic catalog are name-based (ADR 020), database ids are not.
        return [
            'summary' => $connection->fetchAllAssociative(
                'SELECT h.public_id AS hospital, h.name, h.size, COUNT(a.id) AS allocations, MIN(a.created_at) AS first, MAX(a.created_at) AS last
                 FROM hospital h LEFT JOIN allocation a ON a.hospital_id = h.id
                 WHERE h.is_participating = true
                 GROUP BY h.public_id, h.name, h.size
                 ORDER BY h.public_id',
            ),
            'allocations' => $connection->fetchAllAssociative(
                'SELECT h.public_id AS hospital, i.name AS import, a.created_at, a.arrival_at, a.gender, a.age, a.urgency,
                        a.transport_type, a.requires_resus, a.requires_cathlab, a.is_cpr, a.is_ventilated, a.is_shock,
                        a.is_pregnant, a.is_with_physician, a.is_work_accident, a.department_was_closed,
                        d.public_id AS department, s.public_id AS speciality, r.public_id AS indication_raw
                 FROM allocation a
                 INNER JOIN hospital h ON h.id = a.hospital_id
                 INNER JOIN import i ON i.id = a.import_id
                 INNER JOIN department d ON d.id = a.department_id
                 INNER JOIN speciality s ON s.id = a.speciality_id
                 INNER JOIN indication_raw r ON r.id = a.indication_raw_id
                 ORDER BY h.public_id, a.created_at, a.arrival_at, a.age, a.gender, d.public_id, r.public_id, a.urgency',
            ),
            'closures' => $connection->fetchAllAssociative(
                'SELECT h.public_id AS hospital, c.starts_at, c.ends_at, c.care_level, c.reason, c.source_group_id, d.public_id AS department
                 FROM closure_interval c
                 INNER JOIN hospital h ON h.id = c.hospital_id
                 INNER JOIN department d ON d.id = c.department_id
                 ORDER BY h.public_id, c.starts_at, d.public_id',
            ),
            'mci' => $connection->fetchAllAssociative(
                'SELECT h.public_id AS hospital, m.mci_id, m.created_at, m.arrival_at
                 FROM mci_case m INNER JOIN hospital h ON h.id = m.hospital_id
                 ORDER BY m.mci_id',
            ),
        ];
    }

    private function profile(int $hospitalId): HospitalProfile
    {
        /** @var HospitalProfileResolver $profiles */
        $profiles = self::getContainer()->get(HospitalProfileResolver::class);
        /** @var FixtureVolumeResolver $volumes */
        $volumes = self::getContainer()->get(FixtureVolumeResolver::class);
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $hospital = $entityManager->find(Hospital::class, $hospitalId);
        self::assertInstanceOf(Hospital::class, $hospital);

        return $profiles->resolve($hospital, $volumes->resolve()->seed);
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW, new \DateTimeZone('Europe/Berlin'));
    }

    private function deleteGeneratedRows(): void
    {
        $connection = $this->connection();
        foreach (['mci_case', 'allocation_stats_projection', 'allocation', 'closure_interval', 'import'] as $table) {
            $connection->executeStatement(sprintf('DELETE FROM %s', $table));
        }
    }
}
