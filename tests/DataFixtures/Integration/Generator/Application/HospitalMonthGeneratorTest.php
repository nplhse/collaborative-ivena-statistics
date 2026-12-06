<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Integration\Generator\Application;

use App\DataFixtures\Generator\Application\HospitalMonthGenerator;
use App\DataFixtures\Generator\Application\ProfileSelection;
use App\DataFixtures\Generator\Application\SyntheticImportMarker;
use App\DataFixtures\Pattern\Application\DefaultPatternPackage;
use App\DataFixtures\Pattern\Package\PatternPackageWriter;
use App\Tests\DataFixtures\Support\GeneratedDataQueries;
use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Filesystem\Filesystem;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * A month added later equals the same month of a full load (ADR 022). Tests that compare with the full load load
 * the test preset `minimal` (`allocations`); the others need only the participating hospitals. The command is
 * tested in {@see \App\Tests\DataFixtures\Functional\Command\GenerateImportsCommandTest}.
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class HospitalMonthGeneratorTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use GeneratedDataQueries;
    use LoadsFixtureGroups;

    /** The generated period of `allocations` ends yesterday, on {@see self::LAST_DAY}. */
    private const string NOW = '2026-10-01 10:00:00';

    private const string LAST_DAY = '2026-09-30';

    private const string MONTH = '2026-08';

    /** Holds the pattern package of a test; removed after it. */
    private string $directory = '';

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::loadFixtureGroupsForTheClass(['participation']);
    }

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable(self::NOW));
        self::bootKernel();
        $this->directory = sys_get_temp_dir().'/pattern-month-'.bin2hex(random_bytes(4));
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testAMonthAddedLaterEqualsTheMonthOfAFullLoad(): void
    {
        self::loadFixtureGroups(['allocations']);
        [$hospitalId, $publicId] = $this->loadedHospital();
        $importId = $this->importId(SyntheticImportMarker::ALLOCATIONS, $publicId, self::MONTH);
        $closureImportId = $this->importId(SyntheticImportMarker::CLOSURES, $publicId, self::MONTH);
        $loaded = $this->describeMonth($importId, $closureImportId);
        $others = $this->describeOthers($importId);
        $this->deleteImport($importId);
        $this->deleteImport($closureImportId);

        $generated = $this->generator()->generate($this->volume(), $this->hospital($hospitalId), self::MONTH, new \DateTimeImmutable(self::LAST_DAY));

        self::assertSame($loaded, $this->describeMonth($generated->importId, $generated->closureImportId), 'same rows as inside the full load');
        self::assertSame(\count($loaded['allocations']), $generated->allocations);
        self::assertSame(\count($loaded['closures']), $generated->closures);
        self::assertSame($others, $this->describeOthers($generated->importId), 'other imports are left alone');
    }

    public function testAMonthWithDataIsRefused(): void
    {
        [$hospital] = $this->hospitalsWithoutData(1);
        $this->generator()->generate($this->volume(), $this->hospital($hospital), self::MONTH, new \DateTimeImmutable(self::LAST_DAY));

        $this->expectException(\DomainException::class);

        $this->generator()->generate($this->volume(), $this->hospital($hospital), self::MONTH, new \DateTimeImmutable(self::LAST_DAY));
    }

    public function testAnExplicitAnnualVolumeSetsThePlannedCount(): void
    {
        [$hospital] = $this->hospitalsWithoutData(1);

        $plan = $this->generator()->plan($this->volume(), $this->hospital($hospital), self::MONTH, new \DateTimeImmutable(self::LAST_DAY), new ProfileSelection(annualVolume: 3650));

        // 3,650 a year are 10 a day: about 310 in August instead of the drawn rate.
        self::assertEqualsWithDelta(310, $plan->allocationCount(), 60);
    }

    /**
     * The test preset `minimal` closes 1 % of the department-hours; an explicit share wins.
     */
    #[DataProvider('closureShares')]
    public function testTheClosureShareComesFromThePresetUnlessOneIsChosen(?ProfileSelection $selection, float $share): void
    {
        [$hospital] = $this->hospitalsWithoutData(1);

        self::assertSame($share, $this->generator()->profile($this->volume(), $this->hospital($hospital), $selection)->closureShare);
    }

    /**
     * @return iterable<string, array{ProfileSelection|null, float}>
     */
    public static function closureShares(): iterable
    {
        yield 'the preset' => [null, 0.01];
        yield 'an explicit share' => [new ProfileSelection(closureShare: 0.25), 0.25];
    }

    /**
     * The code defaults written as a package give the same rows as the code defaults; the marker records
     * the package checksum instead of `defaults` (#883).
     */
    public function testAPackageOfTheDefaultsGivesTheSameRowsAndIsRecordedInTheMarker(): void
    {
        self::loadFixtureGroups(['allocations']);
        [$hospitalId, $publicId] = $this->loadedHospital();
        $importId = $this->importId(SyntheticImportMarker::ALLOCATIONS, $publicId, self::MONTH);
        $closureImportId = $this->importId(SyntheticImportMarker::CLOSURES, $publicId, self::MONTH);
        $loaded = $this->describeMonth($importId, $closureImportId);
        $this->deleteImport($importId);
        $this->deleteImport($closureImportId);
        /** @var PatternPackageWriter $writer */
        $writer = self::getContainer()->get(PatternPackageWriter::class);
        $package = $writer->seal(DefaultPatternPackage::build(new \DateTimeImmutable('2026-10-01T00:00:00+00:00')));
        $writer->write($this->directory.'/defaults.json', $package);

        $generated = $this->generator()->generate($this->volume()->withPatterns($this->directory.'/defaults.json'), $this->hospital($hospitalId), self::MONTH, new \DateTimeImmutable(self::LAST_DAY));

        $marker = 'synthetic/allocations/seed-740/'.$package->meta->checksum->value.'/'.$publicId.'/'.self::MONTH.'.csv';
        self::assertSame($marker, $this->connection()->fetchOne('SELECT file_path FROM import WHERE id = :id', ['id' => $generated->importId]), 'the allocation marker records the package checksum');
        self::assertSame(str_replace('synthetic/allocations/', 'synthetic/closures/', $marker), $this->connection()->fetchOne('SELECT file_path FROM import WHERE id = :id', ['id' => $generated->closureImportId]), 'the closure marker records the package checksum');
        $month = $this->describeMonth($generated->importId, $generated->closureImportId);
        self::assertSame($loaded['allocations'], $month['allocations'], 'same allocations as with the code defaults');
        self::assertSame($loaded['closures'], $month['closures']);
        self::assertSame($loaded['mci'], $month['mci']);
    }

    /**
     * The hospital of the first generated allocation import of the full load.
     *
     * @return array{int, string} id and public id
     */
    private function loadedHospital(): array
    {
        $hospitalId = (int) $this->connection()->fetchOne('SELECT hospital_id FROM import WHERE file_path LIKE \'synthetic/allocations/%\' ORDER BY file_path LIMIT 1');

        return [$hospitalId, $this->publicId($hospitalId)];
    }

    /**
     * @return array{allocations: list<array<string, mixed>>, mci: list<array<string, mixed>>, closures: list<array<string, mixed>>, import: array<string, mixed>|false, closure_import: array<string, mixed>|false}
     */
    private function describeMonth(int $importId, int $closureImportId): array
    {
        $connection = $this->connection();

        return [
            'import' => $connection->fetchAssociative('SELECT name, file_path, row_count, status, created_at FROM import WHERE id = :id', ['id' => $importId]),
            'closure_import' => $connection->fetchAssociative('SELECT name, file_path, row_count, status, type, created_at FROM import WHERE id = :id', ['id' => $closureImportId]),
            'closures' => $connection->fetchAllAssociative(
                'SELECT c.starts_at, c.ends_at, c.care_level, c.reason, c.source_group_id, d.public_id AS department
                 FROM closure_interval c INNER JOIN department d ON d.id = c.department_id
                 WHERE c.import_id = :id ORDER BY c.starts_at, d.public_id',
                ['id' => $closureImportId],
            ),
            'allocations' => $connection->fetchAllAssociative(
                'SELECT a.created_at, a.arrival_at, a.gender, a.age, a.urgency, a.transport_type, a.requires_resus,
                        a.requires_cathlab, a.is_cpr, a.department_was_closed, d.public_id AS department, r.public_id AS indication_raw
                 FROM allocation a
                 INNER JOIN department d ON d.id = a.department_id
                 INNER JOIN indication_raw r ON r.id = a.indication_raw_id
                 WHERE a.import_id = :id
                 ORDER BY a.created_at, a.arrival_at, a.age, a.gender, d.public_id, r.public_id, a.urgency',
                ['id' => $importId],
            ),
            'mci' => $connection->fetchAllAssociative('SELECT mci_id, created_at, arrival_at FROM mci_case WHERE import_id = :id ORDER BY mci_id', ['id' => $importId]),
        ];
    }

    /**
     * @return array<string, mixed>|false
     */
    private function describeOthers(int $importId): array|false
    {
        return $this->connection()->fetchAssociative(
            'SELECT COUNT(*) AS allocations, MIN(id) AS first_id, MAX(id) AS last_id,
                    md5(string_agg(concat_ws(\'|\', id, created_at, age, urgency), \',\' ORDER BY id)) AS checksum
             FROM allocation WHERE import_id <> :id',
            ['id' => $importId],
        );
    }

    private function generator(): HospitalMonthGenerator
    {
        /** @var HospitalMonthGenerator $generator */
        $generator = self::getContainer()->get(HospitalMonthGenerator::class);

        return $generator;
    }
}
