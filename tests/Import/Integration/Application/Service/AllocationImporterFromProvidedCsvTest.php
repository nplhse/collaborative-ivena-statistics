<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Service;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\IndicationRaw;
use App\Allocation\Domain\IndicationKey;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SecondaryTransportFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Repository\AllocationRepository;
use App\Allocation\Infrastructure\Repository\MciCaseRepository;
use App\Import\Application\Factory\AllocationImporterFactory;
use App\Import\Application\ShortName\ShortNameRowCheck;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Adapter\SplCsvRejectWriter;
use App\Import\Infrastructure\Adapter\SplCsvRowReader;
use App\Import\Infrastructure\Adapter\SplCsvStreamFactory;
use App\Import\Infrastructure\Charset\EncodingDetector;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * The importer on real CSV files, read and rejected by the CSV adapters.
 *
 * Both sample files (tests/Import/Fixtures/*_import_sample.csv) hold 5 rows:
 * - Row 1: valid
 * - Row 2: valid (gender D → X)
 * - Row 3: invalid age (100) → rejected (W3 #127)
 * - Row 4: valid (cross-day arrival)
 * - Row 5: valid (createdAt prefers Erstellungsdatum)
 *
 * Summary: total=5, ok=4, rejected=1
 */
final class AllocationImporterFromProvidedCsvTest extends DatabaseKernelTestCase
{
    private const string OMI_HEADER = '"Versorgungsbereich";"KHS-Versorgungsgebiet";"Krankenhaus";"Krankenhaus-Kurzname";"Datum (Eintreffzeit)";"Uhrzeit (Eintreffzeit)";"Geschlecht";"Alter";"Schockraum";"Herzkatheter";"Reanimation";"Beatmet";"Schock";"Schwanger";"Arztbegleitet";"Transportmittel";"Datum (Erstellungsdatum)";"Uhrzeit (Erstellungsdatum)";"PZC";"Fachgebiet";"Fachbereich";"Fachbereich war abgemeldet?";"Anlass";"Grund";"Ansteckungsfähig";"PZC und Text";"MANV";"MANV-ID"';

    private string $workDir;
    private Import $import;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->workDir = sys_get_temp_dir().'/allocation-importer-'.bin2hex(random_bytes(4));

        // The reference factories pick an existing user as creator, so the user is stored first.
        UserFactory::createOne();
        $created = flush_after(static function (): Import {
            $state = StateFactory::createOne(['name' => 'Test State']);
            $area = DispatchAreaFactory::createOne(['name' => 'Test Area', 'state' => $state]);
            $hospital = HospitalFactory::createOne(['name' => 'Test Hospital', 'state' => $state, 'dispatchArea' => $area]);

            SpecialityFactory::createOne(['name' => 'Innere Medizin']);
            DepartmentFactory::createOne(['name' => 'Kardiologie']);
            AssignmentFactory::createOne(['name' => 'Patient']);
            AssignmentFactory::createOne(['name' => 'RD']);
            AssignmentFactory::createOne(['name' => 'ZLST']);
            OccasionFactory::createOne(['name' => 'aus Arztpraxis']);
            OccasionFactory::createOne(['name' => 'Häuslicher Einsatz']);
            OccasionFactory::createOne(['name' => 'Öffentlicher Raum']);
            OccasionFactory::createOne(['name' => 'Sonstiger Einsatz']);
            SecondaryTransportFactory::createOne(['name' => 'Kapazitätsengpass']);
            InfectionFactory::createOne(['name' => 'Noro']);
            InfectionFactory::createOne(['name' => 'Keine']);
            InfectionFactory::createOne(['name' => 'V.a. COVID']);
            IndicationRawFactory::createOne(['name' => 'Test Indication', 'code' => 123, 'hash' => IndicationKey::hashFrom('123', 'Test Indication')]);

            return ImportFactory::createOne(['name' => 'Test Import', 'hospital' => $hospital, 'status' => ImportStatus::PENDING]);
        });

        $import = self::getContainer()->get(EntityManagerInterface::class)->find(Import::class, $created->getId());
        self::assertInstanceOf(Import::class, $import);
        $this->import = $import;
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->workDir);

        parent::tearDown();
    }

    /**
     * @param class-string<AllocationRepository|MciCaseRepository> $repositoryClass
     */
    #[DataProvider('sampleFiles')]
    public function testImporterRunsOnSampleAndPersists4RowsWrites1Reject(string $fixtureFile, string $repositoryClass): void
    {
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $reader = $this->reader($projectDir.'/tests/Import/Fixtures/'.$fixtureFile);
        $rejectWriter = $this->startedRejectWriter();

        $summary = self::getContainer()->get(AllocationImporterFactory::class)->create($reader, $rejectWriter, $this->ownShortNames())->import($this->import);

        self::assertSame(5, $summary->total);
        self::assertSame(4, $summary->ok);
        self::assertSame(1, $summary->rejected);
        $repository = self::getContainer()->get($repositoryClass);
        self::assertSame(4, $repository->count([]), 'Expected 4 persisted rows');
        $rejectPath = $rejectWriter->getPath();
        self::assertIsString($rejectPath);
        self::assertFileExists($rejectPath, 'Reject file not written');
        self::assertCount(2, (array) file($rejectPath, FILE_IGNORE_NEW_LINES), 'Reject CSV should contain header + exactly 1 rejected row');
        $first = $repository->findOneBy([], ['id' => 'ASC']);
        self::assertNotNull($first);
        self::assertSame('2025-01-07 10:19', $first->getCreatedAt()?->format('Y-m-d H:i'));
        self::assertSame('2025-01-07 13:14', $first->getArrivalAt()?->format('Y-m-d H:i'));
    }

    /**
     * @return iterable<string, array{string, class-string<AllocationRepository|MciCaseRepository>}>
     */
    public static function sampleFiles(): iterable
    {
        yield 'allocations' => ['allocation_import_sample.csv', AllocationRepository::class];
        yield 'MCI cases' => ['mci_case_import_sample.csv', MciCaseRepository::class];
    }

    public function testUnescapedOmiQuotesImportAsAllocationNotMciReject(): void
    {
        $row = '"Test Area";"1";"Testkrankenhaus Musterstadt, Teststraße 1, 12345 Musterstadt";"KH Test";"07.01.2025";"13:14";"W";"74";"S+";"H+";"R+";"B-";"";"Schwanger";"N+";"Boden";"07.01.2025";"10:19";"332731";"Innere Medizin";"Kardiologie";"Ja";"Häuslicher Einsatz";"RD";"Noro";"332 STEMI / "OMI"";"";""';
        $reader = $this->reader($this->writeCsv(self::OMI_HEADER."\n".$row."\n"));

        $summary = self::getContainer()->get(AllocationImporterFactory::class)->create($reader, $this->startedRejectWriter(), $this->ownShortNames())->import($this->import);

        self::assertSame(1, $summary->total);
        self::assertSame(1, $summary->ok);
        self::assertSame(0, $summary->rejected);
        $raw = $this->onlyAllocation()->getIndicationRaw();
        self::assertInstanceOf(IndicationRaw::class, $raw);
        self::assertSame('STEMI / "OMI"', $raw->getName());
        self::assertSame(332, $raw->getCode());
    }

    public function testMixedQuoteOmiLeftoverHashesLikeAsciiOmi(): void
    {
        $row = '"Test Area";"1";"Testkrankenhaus Musterstadt, Teststraße 1, 12345 Musterstadt";"KH Test";"07.01.2025";"13:14";"W";"74";"S+";"H+";"R+";"B-";"";"Schwanger";"N+";"Boden";"07.01.2025";"10:19";"332731";"Innere Medizin";"Kardiologie";"Ja";"Häuslicher Einsatz";"RD";"Noro";"332 STEMI / \\OMI\\"""";"";""';
        $reader = $this->reader($this->writeCsv(self::OMI_HEADER."\n".$row."\n"));

        $summary = self::getContainer()->get(AllocationImporterFactory::class)->create($reader, $this->startedRejectWriter(), $this->ownShortNames())->import($this->import);

        self::assertSame(1, $summary->total);
        self::assertSame(1, $summary->ok);
        self::assertSame(0, $summary->rejected);
        $raw = $this->onlyAllocation()->getIndicationRaw();
        self::assertInstanceOf(IndicationRaw::class, $raw);
        self::assertSame(332, $raw->getCode());
        self::assertSame(IndicationKey::hashFrom('332', 'STEMI / "OMI"'), $raw->getHash());
    }

    /**
     * An IVENA export in the DOS code page CP850 (ä = 0x84): its umlauts survive, so the columns "Ansteckungsfähig"
     * and "Sekundäranlass" are read and values with umlauts match the catalog (#2653).
     */
    public function testCp850ExportKeepsItsUmlauts(): void
    {
        $row = '"Test Area";"1";"Testkrankenhaus Musterstadt";"KH Rüsselsheim";"07.01.2025";"13:14";"W";"74";"S+";"H+";"R+";"B-";"";"Schwanger";"N+";"Boden";"07.01.2025";"10:19";"332731";"Innere Medizin";"Kardiologie";"Ja";"Häuslicher Einsatz";"RD";"Noro";"332 STEMI";"";"";"Kapazitätsengpass"';
        $csv = iconv('UTF-8', 'CP850', self::OMI_HEADER.';"Sekundäranlass"'."\n".$row."\n");
        self::assertIsString($csv);
        $reader = $this->reader($this->writeCsv($csv), encodingHint: 'auto');

        $summary = self::getContainer()->get(AllocationImporterFactory::class)->create($reader, $this->startedRejectWriter(), $this->ownShortNames())->import($this->import);

        self::assertSame(1, $summary->ok);
        self::assertSame(0, $summary->rejected);
        $allocation = $this->onlyAllocation();
        self::assertSame('Häuslicher Einsatz', $allocation->getOccasion()?->getName());
        self::assertSame('Noro', $allocation->getInfection()?->getName());
        self::assertSame('Kapazitätsengpass', $allocation->getSecondaryTransport()?->getName());
    }

    private function reader(string $path, string $encodingHint = 'UTF-8'): SplCsvRowReader
    {
        return new SplCsvRowReader(
            new \SplFileObject($path, 'r'),
            new EncodingDetector(),
            new SplCsvStreamFactory(new NullLogger()),
            encodingHint: $encodingHint,
            delimiter: ';',
            enclosure: '"',
        );
    }

    private function startedRejectWriter(): SplCsvRejectWriter
    {
        $writer = new SplCsvRejectWriter(
            filesystem: new Filesystem(),
            rejectsBaseDir: $this->workDir.'/rejects',
            clock: new MockClock('2026-03-15 10:00:00'),
            delimiter: ';',
            enclosure: "\0",
            escape: '\\',
        );
        $writer->start($this->import);

        return $writer;
    }

    private function writeCsv(string $contents): string
    {
        $path = $this->workDir.'/allocations.csv';
        new Filesystem()->dumpFile($path, $contents);

        return $path;
    }

    private function onlyAllocation(): Allocation
    {
        $allocations = self::getContainer()->get(AllocationRepository::class)->findAll();
        self::assertCount(1, $allocations);

        return $allocations[0];
    }

    /** The short names of the sample files belong to the hospital of the import. */
    private function ownShortNames(): ShortNameRowCheck
    {
        $hospitalId = (int) $this->import->getHospital()?->getId();

        return new ShortNameRowCheck($hospitalId, ['kh test' => $hospitalId, 'kh rüsselsheim' => $hospitalId]);
    }
}
