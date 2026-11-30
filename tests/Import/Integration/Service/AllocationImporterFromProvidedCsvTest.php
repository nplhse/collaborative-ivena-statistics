<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Service;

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
use App\Import\Application\Factory\AllocationImporterFactory;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Adapter\SplCsvRejectWriter;
use App\Import\Infrastructure\Adapter\SplCsvRowReader;
use App\Import\Infrastructure\Adapter\SplCsvStreamFactory;
use App\Import\Infrastructure\Charset\EncodingDetector;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Expectations for the sample file (5 rows):
 * - Row 1: valid
 * - Row 2: valid (gender D → X)
 * - Row 3: invalid age (100) → rejected
 * - Row 4: valid (cross-day arrival)
 * - Row 5: valid (createdAt prefers Erstellungsdatum)
 *
 * Summary: total=5, ok=4, rejected=1
 */ #[ResetDatabase]
final class AllocationImporterFromProvidedCsvTest extends KernelTestCase
{
    private string $fixtureFile = 'allocation_import_sample.csv';
    private string $rejectDir = 'var/tests/rejects';

    private string $fixturePath;

    private AllocationImporterFactory $importerFactory;
    private LoggerInterface $logger;
    private Filesystem $fs;

    private Import $import;

    protected function setUp(): void
    {
        self::bootKernel();

        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');

        $this->fixturePath = $projectDir.'/tests/Import/Fixtures/'.$this->fixtureFile;
        self::assertFileExists($this->fixturePath, 'Fixture CSV missing at '.$this->fixturePath);

        $rejectBaseDir = $projectDir.'/'.$this->rejectDir;
        @mkdir($rejectBaseDir, 0775, true);

        $this->importerFactory = self::getContainer()->get(AllocationImporterFactory::class);
        $this->logger = self::getContainer()->get(LoggerInterface::class);
        $this->fs = self::getContainer()->get(Filesystem::class);

        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        $user = UserFactory::createOne();
        $em->getRepository(User::class)->find($user->getId());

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
        InfectionFactory::createOne(['name' => 'V.a. COVID']);

        IndicationRawFactory::createOne(['name' => 'Test Indication', 'code' => 123, 'hash' => '070f5e78cc3ce4b3c3378aeaa0a304a4']);

        $importFA = ImportFactory::createOne([
            'name' => 'Test Import',
            'hospital' => $hospital,
            'status' => ImportStatus::PENDING,
        ]);

        /** @var Import $managedImport */
        $managedImport = $em->getRepository(Import::class)->find($importFA->getId());
        $this->import = $managedImport;
    }

    public function testImporterRunsOnSampleAndPersists4RowsWrites1Reject(): void
    {
        // Arrange
        $reader = new SplCsvRowReader(
            new \SplFileObject($this->fixturePath, 'r'),
            new EncodingDetector(),
            new SplCsvStreamFactory($this->logger),
            encodingHint: 'UTF-8',
            delimiter: ';',
            enclosure: '"',
        );

        $rejectWriter = new SplCsvRejectWriter(
            filesystem: $this->fs,
            rejectsBaseDir: $this->rejectDir, clock: new NativeClock(),
            delimiter: ';',
            enclosure: "\0",
            escape: '\\');

        $rejectWriter->start($this->import);

        $importer = $this->importerFactory->create($reader, $rejectWriter);

        // Act
        $summary = $importer->import($this->import);

        // Assert summary
        self::assertSame(5, $summary->total);
        self::assertSame(4, $summary->ok);
        self::assertSame(1, $summary->rejected);

        /** @var AllocationRepository $repo */
        $repo = self::getContainer()->get(AllocationRepository::class);
        self::assertSame(4, $repo->count([]), 'Expected 4 persisted allocations');

        $rejectPath = $rejectWriter->getPath();
        self::assertIsString($rejectPath);
        self::assertNotSame('', $rejectPath);
        self::assertFileExists($rejectPath, 'Reject file not written');

        $lines = file($rejectPath, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        self::assertCount(2, $lines, 'Reject CSV should contain header + exactly 1 rejected row');

        $alloc = $repo->findOneBy([], ['id' => 'ASC']);
        self::assertNotNull($alloc);
        self::assertSame('2025-01-07 10:19', $alloc->getCreatedAt()->format('Y-m-d H:i'));
        self::assertSame('2025-01-07 13:14', $alloc->getArrivalAt()->format('Y-m-d H:i'));
    }

    public function testUnescapedOmiQuotesImportAsAllocationNotMciReject(): void
    {
        $path = $this->writeStemiOmiFixture();

        $reader = new SplCsvRowReader(
            new \SplFileObject($path, 'r'),
            new EncodingDetector(),
            new SplCsvStreamFactory($this->logger),
            encodingHint: 'UTF-8',
        );

        $rejectWriter = new SplCsvRejectWriter(
            filesystem: $this->fs,
            rejectsBaseDir: $this->rejectDir, clock: new NativeClock(),
            delimiter: ';',
            enclosure: "\0",
            escape: '\\');
        $rejectWriter->start($this->import);

        $summary = $this->importerFactory->create($reader, $rejectWriter)->import($this->import);

        self::assertSame(1, $summary->total);
        self::assertSame(1, $summary->ok);
        self::assertSame(0, $summary->rejected);

        /** @var AllocationRepository $repo */
        $repo = self::getContainer()->get(AllocationRepository::class);
        $alloc = $repo->findOneBy([]);
        self::assertInstanceOf(Allocation::class, $alloc);
        $raw = $alloc->getIndicationRaw();
        self::assertInstanceOf(IndicationRaw::class, $raw);
        self::assertSame('STEMI / "OMI"', $raw->getName());
        self::assertSame(332, $raw->getCode());
        @unlink($path);
    }

    public function testMixedQuoteOmiLeftoverHashesLikeAsciiOmi(): void
    {
        $path = $this->writeMixedQuoteStemiOmiFixture();

        $reader = new SplCsvRowReader(
            new \SplFileObject($path, 'r'),
            new EncodingDetector(),
            new SplCsvStreamFactory($this->logger),
            encodingHint: 'UTF-8',
        );

        $rejectWriter = new SplCsvRejectWriter(
            filesystem: $this->fs,
            rejectsBaseDir: $this->rejectDir, clock: new NativeClock(),
            delimiter: ';',
            enclosure: "\0",
            escape: '\\');
        $rejectWriter->start($this->import);

        $summary = $this->importerFactory->create($reader, $rejectWriter)->import($this->import);

        self::assertSame(1, $summary->total);
        self::assertSame(1, $summary->ok);
        self::assertSame(0, $summary->rejected);

        /** @var AllocationRepository $repo */
        $repo = self::getContainer()->get(AllocationRepository::class);
        $alloc = $repo->findOneBy([]);
        self::assertInstanceOf(Allocation::class, $alloc);
        $raw = $alloc->getIndicationRaw();
        self::assertInstanceOf(IndicationRaw::class, $raw);
        self::assertSame(332, $raw->getCode());
        self::assertSame(
            IndicationKey::hashFrom('332', 'STEMI / "OMI"'),
            $raw->getHash(),
        );
        @unlink($path);
    }

    private function writeStemiOmiFixture(): string
    {
        $header = '"Versorgungsbereich";"KHS-Versorgungsgebiet";"Krankenhaus";"Krankenhaus-Kurzname";"Datum (Eintreffzeit)";"Uhrzeit (Eintreffzeit)";"Geschlecht";"Alter";"Schockraum";"Herzkatheter";"Reanimation";"Beatmet";"Schock";"Schwanger";"Arztbegleitet";"Transportmittel";"Datum (Erstellungsdatum)";"Uhrzeit (Erstellungsdatum)";"PZC";"Fachgebiet";"Fachbereich";"Fachbereich war abgemeldet?";"Anlass";"Grund";"Ansteckungsfähig";"PZC und Text";"MANV";"MANV-ID"';
        $row = '"Test Area";"1";"Testkrankenhaus Musterstadt, Teststraße 1, 12345 Musterstadt";"KH Test";"07.01.2025";"13:14";"W";"74";"S+";"H+";"R+";"B-";"";"Schwanger";"N+";"Boden";"07.01.2025";"10:19";"332731";"Innere Medizin";"Kardiologie";"Ja";"Häuslicher Einsatz";"RD";"Noro";"332 STEMI / "OMI"";"";""';

        $path = sys_get_temp_dir().'/allocation_stemi_omi_'.bin2hex(random_bytes(4)).'.csv';
        file_put_contents($path, $header."\n".$row."\n");

        return $path;
    }

    private function writeMixedQuoteStemiOmiFixture(): string
    {
        $header = '"Versorgungsbereich";"KHS-Versorgungsgebiet";"Krankenhaus";"Krankenhaus-Kurzname";"Datum (Eintreffzeit)";"Uhrzeit (Eintreffzeit)";"Geschlecht";"Alter";"Schockraum";"Herzkatheter";"Reanimation";"Beatmet";"Schock";"Schwanger";"Arztbegleitet";"Transportmittel";"Datum (Erstellungsdatum)";"Uhrzeit (Erstellungsdatum)";"PZC";"Fachgebiet";"Fachbereich";"Fachbereich war abgemeldet?";"Anlass";"Grund";"Ansteckungsfähig";"PZC und Text";"MANV";"MANV-ID"';
        $row = '"Test Area";"1";"Testkrankenhaus Musterstadt, Teststraße 1, 12345 Musterstadt";"KH Test";"07.01.2025";"13:14";"W";"74";"S+";"H+";"R+";"B-";"";"Schwanger";"N+";"Boden";"07.01.2025";"10:19";"332731";"Innere Medizin";"Kardiologie";"Ja";"Häuslicher Einsatz";"RD";"Noro";"332 STEMI / \\OMI\\"""";"";""';

        $path = sys_get_temp_dir().'/allocation_stemi_omi_mixed_'.bin2hex(random_bytes(4)).'.csv';
        file_put_contents($path, $header."\n".$row."\n");

        return $path;
    }
}
