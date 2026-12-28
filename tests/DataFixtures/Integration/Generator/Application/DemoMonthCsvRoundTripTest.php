<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Integration\Generator\Application;

use App\Allocation\Domain\Entity\Hospital;
use App\DataFixtures\FixtureVolumeResolver;
use App\DataFixtures\Generator\Application\HospitalMonthGenerator;
use App\DataFixtures\Generator\Infrastructure\Csv\IvenaCsvFile;
use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Application\Message\ImportClosuresMessage;
use App\Import\Application\MessageHandler\ImportAllocationsMessageHandler;
use App\Import\Application\MessageHandler\ImportClosuresMessageHandler;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Tests\DataFixtures\Support\GeneratedDataQueries;
use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use App\User\Domain\Entity\User;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The demo CSV of #791 is a genuine round trip: a month exported by `app:demo:csv` and uploaded through the
 * normal import handlers gives the same allocations and closures as the generator writes for that month.
 * The tests load only the participating hospitals and generate the months they need for one of them.
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class DemoMonthCsvRoundTripTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use GeneratedDataQueries;
    use LoadsFixtureGroups;

    /** Today; the last complete day is yesterday, {@see self::LAST_DAY}. */
    private const string NOW = '2026-10-01 10:00:00';

    private const string LAST_DAY = '2026-09-30';

    private const string MONTH = '2026-08';

    /** Holds the exported files and their uploads below the import directory; removed after each test. */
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
        $this->directory = (string) self::getContainer()->getParameter('app.imports_base_dir').'/_tests/demo-csv/'.bin2hex(random_bytes(4));
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testAnExportedMonthImportsToTheRowsTheGeneratorWrites(): void
    {
        $hospital = $this->ownedHospital();
        $owner = $hospital->getOwner();
        self::assertInstanceOf(User::class, $owner);
        $generated = $this->generateMonth($hospital, self::MONTH);
        $generatedAllocations = $this->allocations($generated['allocations']);
        $generatedClosures = $this->closures($generated['closures']);
        self::assertNotEmpty($generatedAllocations);
        self::assertNotEmpty($generatedClosures, 'the month has closures, so the closure file is tested too');
        // The export refuses a month with data: the generated rows are kept for the comparison, the month is freed.
        $this->deleteImport($generated['allocations']);
        $this->deleteImport($generated['closures']);

        $tester = $this->export($hospital, ['--month' => self::MONTH]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $files = $this->exportedFiles();
        self::assertCount(2, $files, 'an allocation and a closure file');
        [$allocationFile, $closureFile] = $files;
        $uploadedAllocations = $this->upload($allocationFile, ImportType::ALLOCATION, $hospital, $owner);
        self::getContainer()->get(ImportAllocationsMessageHandler::class)(new ImportAllocationsMessage($uploadedAllocations, $this->uploadRun($uploadedAllocations)));
        $uploadedClosures = $this->upload($closureFile, ImportType::CLOSURE, $hospital, $owner);
        self::getContainer()->get(ImportClosuresMessageHandler::class)(new ImportClosuresMessage($uploadedClosures, $this->uploadRun($uploadedClosures)));

        self::assertStringEndsWith('_allocations.csv', $allocationFile);
        self::assertStringEndsWith('_closures.csv', $closureFile);
        $allocationCsv = (string) file_get_contents($allocationFile);
        self::assertSame(\count($generatedAllocations), substr_count($allocationCsv, '"'.IvenaCsvFile::SYNTHETIC_REMARK.'"'), 'every allocation row says it is synthetic');
        self::assertSame(\count($generatedAllocations), substr_count($allocationCsv, ';"SYNTH-'), 'every case number says it is synthetic');
        self::assertSame(\count($generatedClosures), substr_count((string) file_get_contents($closureFile), '"'.IvenaCsvFile::SYNTHETIC_REMARK.'"'));

        $connection = $this->connection();
        // The import accepts ages 0 (infants) to 99 and rejects the others (#127).
        $outsideImportAges = array_values(array_filter($generatedAllocations, static fn (array $row): bool => $row['age'] < 0 || $row['age'] > 99));
        $importable = array_values(array_filter($generatedAllocations, static fn (array $row): bool => $row['age'] >= 0 && $row['age'] <= 99));
        self::assertSame(
            ['status' => ImportStatus::COMPLETED->value, 'rows_passed' => \count($importable), 'rows_rejected' => \count($outsideImportAges)],
            $connection->fetchAssociative('SELECT status, rows_passed, rows_rejected FROM import WHERE id = :id', ['id' => $uploadedAllocations]),
        );
        self::assertSame(
            array_fill(0, \count($outsideImportAges), '["age: This value should be between 0 and 99."]'),
            $connection->fetchFirstColumn('SELECT messages FROM import_reject WHERE import_id = :id ORDER BY line_number', ['id' => $uploadedAllocations]),
            'only rows with an age outside the import range are rejected',
        );
        self::assertSame(
            ['status' => ImportStatus::COMPLETED->value, 'rows_passed' => \count($generatedClosures), 'rows_rejected' => 0],
            $connection->fetchAssociative('SELECT status, rows_passed, rows_rejected FROM import WHERE id = :id', ['id' => $uploadedClosures]),
        );
        self::assertSame($importable, $this->allocations($uploadedAllocations), 'the upload gives the rows the generator writes');
        self::assertSame(
            \count($importable),
            (int) $connection->fetchOne('SELECT COUNT(*) FROM allocation_stats_projection WHERE import_id = :id', ['id' => $uploadedAllocations]),
            'the normal projection runs for the upload',
        );
        self::assertSame($generatedClosures, $this->closures($uploadedClosures));
        self::assertSame(
            [IvenaCsvFile::SYNTHETIC_REMARK],
            $connection->fetchFirstColumn('SELECT DISTINCT notes FROM allocation WHERE import_id = :id', ['id' => $uploadedAllocations]),
            'the allocations keep the synthetic remark',
        );
    }

    /**
     * @param array<string, string> $options
     */
    #[DataProvider('refusedExports')]
    public function testAMonthThatCannotBeUploadedIsNotExported(string $generatedMonth, array $options, string $message): void
    {
        $hospital = $this->ownedHospital();
        $this->generateMonth($hospital, $generatedMonth);

        $tester = $this->export($hospital, $options);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString($message, $tester->getDisplay());
        self::assertSame([], $this->exportedFiles());
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function refusedExports(): iterable
    {
        yield 'a month with data' => ['2026-08', ['--month' => '2026-08'], 'already has allocations'];
        // The default is the month after the newest data; October 2026 ends after the last complete day.
        yield 'a default month that is not complete' => ['2026-09', [], '2026-10 ends after 2026-09-30'];
    }

    /**
     * A participating hospital of the synthetic catalog with an owner, who uploads the files.
     */
    private function ownedHospital(): Hospital
    {
        $id = (int) $this->connection()->fetchOne('SELECT id FROM hospital WHERE is_participating AND owner_id IS NOT NULL ORDER BY id LIMIT 1');
        $hospital = $this->entityManager()->find(Hospital::class, $id);
        self::assertInstanceOf(Hospital::class, $hospital);

        return $hospital;
    }

    /**
     * @return array{allocations: int, closures: int} the ids of the allocation and the closure import
     */
    private function generateMonth(Hospital $hospital, string $month): array
    {
        /** @var FixtureVolumeResolver $volumes */
        $volumes = self::getContainer()->get(FixtureVolumeResolver::class);
        /** @var HospitalMonthGenerator $generator */
        $generator = self::getContainer()->get(HospitalMonthGenerator::class);
        $generated = $generator->generate($volumes->resolve(), $hospital, $month, new \DateTimeImmutable(self::LAST_DAY));

        return ['allocations' => $generated->importId, 'closures' => $generated->closureImportId];
    }

    public function testTheExportExpectsAnExistingHospitalId(): void
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:demo:csv'));

        self::assertSame(Command::INVALID, $tester->execute(['--output-dir' => $this->directory.'/export']));
        self::assertStringContainsString('Pass --hospital=<id> of an existing hospital.', $tester->getDisplay());
        self::assertSame(Command::INVALID, $tester->execute(['--hospital' => '0199a1b2-0000-7000-8000-000000000000', '--output-dir' => $this->directory.'/export']));
        self::assertStringContainsString('--hospital expects the ID of a hospital', $tester->getDisplay());
        self::assertSame(Command::INVALID, $tester->execute(['--hospital' => '999999', '--output-dir' => $this->directory.'/export']));
        self::assertStringContainsString('No hospital found with ID 999999.', $tester->getDisplay());
    }

    /**
     * @param array<string, string> $options
     */
    private function export(Hospital $hospital, array $options): CommandTester
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:demo:csv'));
        $tester->execute(['--hospital' => (string) $hospital->getId(), '--output-dir' => $this->directory.'/export', ...$options]);

        return $tester;
    }

    /**
     * @return list<string>
     */
    private function exportedFiles(): array
    {
        $files = glob($this->directory.'/export/*.csv') ?: [];
        sort($files);

        return $files;
    }

    /**
     * Copies a file under the import directory and registers it like the upload form does.
     */
    private function upload(string $file, ImportType $type, Hospital $hospital, User $creator): int
    {
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $target = $this->directory.'/upload/'.basename($file);
        new Filesystem()->copy($file, $target);

        $em = $this->entityManager();
        $import = new Import()
            ->setName('Demo upload '.$type->value)
            ->setHospital($em->getReference(Hospital::class, (int) $hospital->getId()))
            ->setCreatedBy($em->getReference(User::class, (int) $creator->getId()))
            ->setType($type)
            ->setStatus(ImportStatus::PENDING)
            ->setFilePath(ltrim(substr($target, \strlen($projectDir)), '/'))
            ->setFileExtension('csv')
            ->setFileMimeType('text/csv')
            ->setFileSize((int) filesize($target))
            ->setRunCount(0)
            ->setRunTime(0)
            ->setRowCount(0);
        $em->persist($import);
        $em->flush();

        return (int) $import->getId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function allocations(int $importId): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT a.created_at, a.arrival_at, a.gender, a.age, a.urgency, a.transport_type, a.requires_resus,
                    a.requires_cathlab, a.is_cpr, a.is_ventilated, a.is_shock, a.is_pregnant, a.is_with_physician,
                    a.is_work_accident, a.department_was_closed, a.hospital_id, a.dispatch_area_id, a.state_id,
                    s.public_id AS speciality, d.public_id AS department, r.public_id AS indication_raw,
                    a.indication_normalized_id, a.assignment_id, a.occasion_id, a.infection_id, a.secondary_transport_id
             FROM allocation a
             INNER JOIN speciality s ON s.id = a.speciality_id
             INNER JOIN department d ON d.id = a.department_id
             INNER JOIN indication_raw r ON r.id = a.indication_raw_id
             WHERE a.import_id = :id
             ORDER BY a.created_at, a.arrival_at, a.age, a.gender, d.public_id, r.public_id, a.urgency, a.transport_type, a.occasion_id, a.assignment_id',
            ['id' => $importId],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function closures(int $importId): array
    {
        return $this->connection()->fetchAllAssociative(
            'SELECT c.starts_at, c.ends_at, c.care_level, c.reason, c.facility_kind, c.source_group_id, c.hospital_id,
                    s.public_id AS speciality, d.public_id AS department
             FROM closure_interval c
             INNER JOIN speciality s ON s.id = c.speciality_id
             INNER JOIN department d ON d.id = c.department_id
             WHERE c.import_id = :id ORDER BY c.starts_at, d.public_id',
            ['id' => $importId],
        );
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        return $entityManager;
    }

    private function uploadRun(int $importId): string
    {
        return self::getContainer()->get(ImportRunLifecycle::class)->register($importId, ImportRunTrigger::Upload)->getId()->toRfc4122();
    }
}
