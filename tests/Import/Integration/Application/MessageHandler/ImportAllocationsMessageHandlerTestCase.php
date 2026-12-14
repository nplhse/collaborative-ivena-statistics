<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\MessageHandler;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Assessment;
use App\Allocation\Domain\Entity\Hospital;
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
use App\Import\Application\Contracts\AllocationPersisterInterface;
use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Application\MessageHandler\ImportAllocationsMessageHandler;
use App\Import\Application\Service\ImportRunCommitGuard;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Adapter\DoctrineAllocationPersister;
use App\Import\Infrastructure\Monitoring\ImportRunTelemetry;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Shared\Application\DateTime\DurationClockInterface;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Tests\Import\Doubles\HookedAllocationPersister;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Filesystem\Filesystem;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * Fixture: one hospital with its owner and the reference catalog the allocation rows below resolve against.
 * The single allocation row is a valid case of 07.01.2025 (created 10:19, arrival 13:14, female, 74 years).
 */
abstract class ImportAllocationsMessageHandlerTestCase extends DatabaseKernelTestCase
{
    protected const string HOSPITAL = 'Testkrankenhaus Musterstadt';

    /** One valid allocation row, keyed by column. */
    protected const array ROW = [
        'Versorgungsbereich' => 'Leitstelle Test Area',
        'KHS-Versorgungsgebiet' => '1',
        'Krankenhaus' => self::HOSPITAL,
        'Krankenhaus-Kurzname' => 'KH Test',
        'Datum' => '07.01.2025',
        'Uhrzeit' => '10:19',
        'Datum (Eintreffzeit)' => '07.01.2025',
        'Uhrzeit (Eintreffzeit)' => '13:14',
        'Geschlecht' => 'W',
        'Alter' => '74',
        'Schockraum' => 'S+',
        'Herzkatheter' => 'H+',
        'Reanimation' => 'R+',
        'Beatmet' => 'B-',
        'Schwanger' => '',
        'Arztbegleitet' => 'N-',
        'Transportmittel' => 'Boden',
        'Datum (Erstellungsdatum)' => '07.01.2025',
        'Uhrzeit (Erstellungsdatum)' => '10:19',
        'PZC' => '123741',
        'Fachgebiet' => 'Innere Medizin',
        'Fachbereich' => 'Kardiologie',
        'Fachbereich war abgemeldet?' => 'Ja',
        'Anlass' => 'aus Arztpraxis',
        'Grund' => 'Patient',
        'Ansteckungsfähig' => 'Noro',
        'PZC und Text' => '123 Test Indication',
    ];

    /** ABCD columns that make the row persist an assessment. */
    protected const array ASSESSMENT = [
        'Airway' => 'A-Frei',
        'Breathing' => 'B-Spontan',
        'Circulation' => 'C-Stabil',
        'Disability' => 'D-Wach',
    ];

    protected EntityManagerInterface $em;
    protected ImportRepository $imports;

    /** @var list<string> */
    private array $writtenDirs = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->imports = $container->get(ImportRepository::class);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->writtenDirs);
        $this->writtenDirs = [];

        parent::tearDown();
    }

    /**
     * Resolved on first use, so a test can replace a collaborator of the handler before.
     */
    protected function handler(): ImportAllocationsMessageHandler
    {
        return self::getContainer()->get(ImportAllocationsMessageHandler::class);
    }

    /**
     * Wraps the real allocation persister, so a test can act after rows were written; call it before the handler
     * is first used.
     */
    protected function hookPersister(): HookedAllocationPersister
    {
        $container = self::getContainer();
        $persister = new HookedAllocationPersister(new DoctrineAllocationPersister(
            $this->em,
            $container->get(ImportRunCommitGuard::class),
            $container->get(ImportRunTelemetry::class),
            $container->get(DurationClockInterface::class),
        ));
        $container->set(AllocationPersisterInterface::class, $persister);

        return $persister;
    }

    /**
     * @return array{owner: User, hospital: Hospital}
     */
    protected function arrangeCatalog(): array
    {
        // The reference factories pick an existing user as creator, so the owner is stored first.
        $owner = UserFactory::createOne(['username' => 'import-owner']);

        return flush_after(static function () use ($owner): array {
            $state = StateFactory::createOne(['name' => 'Hessen']);
            $dispatch = DispatchAreaFactory::createOne(['name' => 'Test Area', 'state' => $state]);
            $hospital = HospitalFactory::createOne([
                'name' => self::HOSPITAL,
                'owner' => $owner,
                'createdBy' => $owner,
                'state' => $state,
                'dispatchArea' => $dispatch,
            ]);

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

            return ['owner' => $owner, 'hospital' => $hospital];
        });
    }

    /**
     * A pending import of the catalog hospital whose file holds the single allocation row.
     *
     * @return array{id: int, csvPath: string}
     */
    protected function arrangeSingleRowSuccessfulCsvImport(bool $withAssessment = false): array
    {
        $columns = $withAssessment ? self::ASSESSMENT : [];

        return $this->arrangeCsvImport($this->singleRowCsv($columns));
    }

    /**
     * A pending import of the catalog hospital whose file is tests/Import/Fixtures/allocation_import_sample.csv
     * (5 rows, the row with age 100 is rejected).
     *
     * @return array{id: int, csvPath: string}
     */
    protected function arrangeAllocationImportSampleCsvImport(): array
    {
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');

        return $this->arrangeCsvImport((string) file_get_contents($projectDir.'/tests/Import/Fixtures/allocation_import_sample.csv'));
    }

    /**
     * @return array{id: int, csvPath: string}
     */
    protected function arrangeCsvImport(string $contents): array
    {
        ['owner' => $owner, 'hospital' => $hospital] = $this->arrangeCatalog();
        ['absolutePath' => $csvPath, 'storedPath' => $storedPath] = $this->writeImportCsvUnderBase('allocations.csv', $contents);

        $import = $this->pendingImport($storedPath, $csvPath)
            ->setHospital($this->em->getReference(Hospital::class, $hospital->getId()))
            ->setCreatedBy($this->em->getReference(User::class, $owner->getId()));
        $this->em->persist($import);
        $this->em->flush();

        return ['id' => (int) $import->getId(), 'csvPath' => $csvPath];
    }

    /**
     * A second pending import of the hospital and creator of the given import.
     */
    protected function arrangeImportOfSameHospital(int $importId, string $contents): int
    {
        $source = $this->imports->find($importId);
        self::assertInstanceOf(Import::class, $source);
        ['absolutePath' => $path, 'storedPath' => $storedPath] = $this->writeImportCsvUnderBase('second.csv', $contents);

        $import = $this->pendingImport($storedPath, $path)
            ->setHospital($source->getHospital())
            ->setCreatedBy($source->getCreatedBy());
        $this->em->persist($import);
        $this->em->flush();

        return (int) $import->getId();
    }

    /**
     * The single allocation row as CSV; $columns adds columns or, with null, removes them.
     *
     * @param array<string, string|null> $columns
     */
    protected function singleRowCsv(array $columns = []): string
    {
        $row = array_filter([...self::ROW, ...$columns], static fn (?string $value): bool => null !== $value);

        return $this->encodeCsvRows(array_keys($row), [array_values($row)]);
    }

    /**
     * Repeats the last row of the file with an unreadable date, so each added row is rejected.
     */
    protected function csvWithRejectedRows(string $csvPath, int $rejectedRows): string
    {
        $lines = preg_split('/\r\n|\n/', rtrim((string) file_get_contents($csvPath))) ?: [];
        $rejectedRow = str_replace('07.01.2025', 'not-a-date', (string) end($lines));

        return implode("\n", [...$lines, ...array_fill(0, $rejectedRows, $rejectedRow)])."\n";
    }

    /**
     * @param list<string>       $header
     * @param list<list<string>> $rows
     */
    protected function encodeCsvRows(array $header, array $rows): string
    {
        $lines = array_map(
            static fn (array $cells): string => implode(';', array_map(self::csvCell(...), $cells)),
            [$header, ...$rows],
        );

        return implode("\n", $lines)."\n";
    }

    protected function createInMemoryImport(User $owner, Hospital $hospital): Import
    {
        $import = $this->pendingImport('in-memory://allocations.csv', null)
            ->setHospital($this->em->getReference(Hospital::class, $hospital->getId()))
            ->setCreatedBy($this->em->getReference(User::class, $owner->getId()));
        $this->em->persist($import);
        $this->em->flush();

        return $import;
    }

    protected function processInNewRun(int $importId): void
    {
        $run = self::getContainer()->get(ImportRunLifecycle::class)->register($importId, ImportRunTrigger::Console);

        $this->handler()->__invoke(new ImportAllocationsMessage($importId, $run->getId()->toRfc4122()));
    }

    protected function countAssessments(): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(Assessment::class, 'a')
            ->getQuery()
            ->getSingleScalarResult();
    }

    protected function countAssessmentsForImport(int $importId): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(DISTINCT ass.id)')
            ->from(Allocation::class, 'a')
            ->join('a.assessment', 'ass')
            ->where('a.import = :importId')
            ->setParameter('importId', $importId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    protected function countAllocationsForImport(int $importId): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(Allocation::class, 'a')
            ->where('a.import = :importId')
            ->setParameter('importId', $importId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    protected function countProjectionRowsForImport(int $importId): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM allocation_stats_projection WHERE import_id = ?',
            [$importId],
        );
    }

    protected function countRejectsForImport(int $importId): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM import_reject WHERE import_id = ?', [$importId]);
    }

    protected function countAuditEntriesForEntityClass(string $entityClass): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(AuditEntry::class, 'a')
            ->andWhere('a.entityClass = :class')
            ->setParameter('class', $entityClass)
            ->getQuery()
            ->getSingleScalarResult();
    }

    protected function countImportAuditEntriesWithIntent(int $importId, string $intent): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(AuditEntry::class, 'a')
            ->andWhere('a.entityClass = :class')
            ->andWhere('a.entityId = :importId')
            ->andWhere('a.intent = :intent')
            ->setParameter('class', Import::class)
            ->setParameter('importId', (string) $importId)
            ->setParameter('intent', $intent)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Writes the file under the imports base directory; tearDown removes it again.
     *
     * @return array{absolutePath: string, storedPath: string}
     */
    protected function writeImportCsvUnderBase(string $basename, string $contents): array
    {
        $container = self::getContainer();
        $importsBaseDir = (string) $container->getParameter('app.imports_base_dir');
        $projectDir = (string) $container->getParameter('kernel.project_dir');
        $targetDir = $importsBaseDir.'/_tests/'.(getenv('TEST_TOKEN') ?: '0').'/'.bin2hex(random_bytes(4));
        $absolutePath = $targetDir.'/'.$basename;

        new Filesystem()->dumpFile($absolutePath, $contents);
        $this->writtenDirs[] = $targetDir;

        $storedPath = ltrim(str_replace('\\', '/', (string) preg_replace('#^'.preg_quote($projectDir, '#').'/?#', '', $absolutePath)), '/');

        return ['absolutePath' => $absolutePath, 'storedPath' => $storedPath];
    }

    private function pendingImport(string $storedPath, ?string $absolutePath): Import
    {
        return new Import()
            ->setName('Allocation import')
            ->setType(ImportType::ALLOCATION)
            ->setStatus(ImportStatus::PENDING)
            ->setFilePath($storedPath)
            ->setFileExtension('csv')
            ->setFileMimeType('text/csv')
            ->setFileSize(null === $absolutePath ? 0 : (int) filesize($absolutePath))
            ->setRunCount(0)
            ->setRunTime(0)
            ->setRowCount(0);
    }

    private static function csvCell(string $value): string
    {
        return 1 === preg_match('/[;"\s]/', $value) ? '"'.str_replace('"', '""', $value).'"' : $value;
    }
}
