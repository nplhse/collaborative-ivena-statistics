<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Service;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Service\ImportDeletionService;
use App\Import\Application\Service\ImportRelatedDataCleanupService;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportBatchRun;
use App\Import\Domain\Entity\ImportBatchRunItem;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Statistics\Application\Message\RebuildAllocationStatsProjection;
use App\Statistics\Application\MessageHandler\RebuildAllocationStatsProjectionHandler;
use App\Statistics\Infrastructure\Entity\ProjectionHospitalDimension;
use App\Statistics\Infrastructure\Query\Overview\OverviewMaterializedViewsInstaller;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Import\TestImportStorage;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;

#[Group('materialized-view')]
final class ImportDeletionServiceTest extends DatabaseKernelTestCase
{
    private EntityManagerInterface $em;
    private ImportRepository $imports;
    private ImportDeletionService $deletionService;
    private Connection $connection;

    /** @var list<string> files a test wrote; the ones the service did not delete are removed in tearDown() */
    private array $writtenFiles = [];

    #[\Override]
    protected function setUp(): void
    {
        $container = self::getContainer();

        $this->em = $container->get(EntityManagerInterface::class);
        $this->imports = $container->get(ImportRepository::class);
        $this->deletionService = $container->get(ImportDeletionService::class);
        $this->connection = $container->get(Connection::class);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->writtenFiles);
        $this->writtenFiles = [];

        parent::tearDown();
    }

    public function testDeleteRemovesImportRelatedDataAndFiles(): void
    {
        ['import' => $import, 'csvPath' => $csvPath, 'importId' => $importId] = $this->arrangeImportWithAllocation();
        $run = new ImportBatchRun(['reason' => 'test-delete']);
        $run->addItem(new ImportBatchRunItem($importId, $import->getName()));
        $this->em->persist($run);
        $this->em->flush();
        self::assertFileExists($csvPath);
        self::assertSame(1, $this->countAllocationsForImport($importId));
        self::assertSame(1, $this->countProjectionRowsForImport($importId));

        $this->deletionService->delete($import);

        self::assertNull($this->imports->find($importId));
        self::assertSame(0, $this->countAllocationsForImport($importId));
        self::assertSame(0, $this->countProjectionRowsForImport($importId));
        self::assertSame(0, $this->countBatchRunItemsForImport($importId));
        self::assertFileDoesNotExist($csvPath);
    }

    public function testDeleteRemovesRelativeImportFilePath(): void
    {
        $relativePath = TestImportStorage::storedPath(self::getContainer(), 'delete-relative-'.bin2hex(random_bytes(4)).'.csv');
        $absolutePath = $this->writeProjectFile($relativePath, "header1;header2\nvalue1;value2\n");
        ['import' => $import, 'importId' => $importId] = $this->arrangeImportWithAllocation(
            namePrefix: 'DeleteRelative',
            filePath: $relativePath,
        );
        self::assertFileExists($absolutePath);

        $this->deletionService->delete($import);

        self::assertNull($this->imports->find($importId));
        self::assertFileDoesNotExist($absolutePath);
    }

    public function testDeleteRemovesRejectFile(): void
    {
        $sourceRelativePath = TestImportStorage::storedPath(self::getContainer(), 'delete-source-'.bin2hex(random_bytes(8)).'.csv');
        $sourcePath = $this->writeProjectFile($sourceRelativePath, "header1;header2\nvalue1;value2\n");
        $rejectRelativePath = TestImportStorage::storedPath(self::getContainer(), 'rejects/delete-reject-'.bin2hex(random_bytes(4)).'.csv');
        $rejectAbsolutePath = $this->writeProjectFile($rejectRelativePath, "row;reason\n1;invalid\n");
        ['import' => $import, 'importId' => $importId] = $this->arrangeImportWithAllocation(
            namePrefix: 'DeleteReject',
            filePath: $sourceRelativePath,
            rejectFilePath: $rejectRelativePath,
        );
        self::assertFileExists($rejectAbsolutePath);

        $this->deletionService->delete($import);

        self::assertNull($this->imports->find($importId));
        self::assertFileDoesNotExist($sourcePath);
        self::assertFileDoesNotExist($rejectAbsolutePath);
    }

    public function testDeleteLastImportRefreshesMaterializedViews(): void
    {
        ['import' => $import, 'hospitalId' => $hospitalId] = $this->arrangeImportWithAllocation();
        self::assertInstanceOf(
            ProjectionHospitalDimension::class,
            $this->em->find(ProjectionHospitalDimension::class, $hospitalId),
        );

        $this->deletionService->delete($import);

        $this->em->clear();
        self::assertNull($this->em->find(ProjectionHospitalDimension::class, $hospitalId));
    }

    public function testDeferredRefreshLeavesTheViewToTheCaller(): void
    {
        ['import' => $import, 'hospitalId' => $hospitalId] = $this->arrangeImportWithAllocation('DeleteDeferred');

        $hospitalLeftProjection = $this->deletionService->delete($import, refreshMaterializedView: false);

        self::assertTrue($hospitalLeftProjection, 'the hospital left the projection');
        $this->em->clear();
        self::assertInstanceOf(
            ProjectionHospitalDimension::class,
            $this->em->find(ProjectionHospitalDimension::class, $hospitalId),
            'the view is not refreshed yet',
        );
    }

    public function testCallerRefreshAfterADeferredDeleteRemovesTheHospitalFromTheView(): void
    {
        ['import' => $import, 'hospitalId' => $hospitalId] = $this->arrangeImportWithAllocation('DeleteDeferred');
        $this->deletionService->delete($import, refreshMaterializedView: false);

        self::getContainer()->get(ImportRelatedDataCleanupService::class)->refreshOverview(['import_ids' => []]);

        $this->em->clear();
        self::assertNull($this->em->find(ProjectionHospitalDimension::class, $hospitalId));
    }

    public function testDeleteImportKeepsHospitalInMaterializedViewsWhenOtherImportsExist(): void
    {
        ['import' => $firstImport, 'hospitalId' => $hospitalId] = $this->arrangeImportWithAllocation('DeleteKeepA');
        $secondImport = $this->arrangeSecondImportForSameHospital($firstImport);

        $this->deletionService->delete($firstImport);

        $this->em->clear();
        self::assertInstanceOf(
            ProjectionHospitalDimension::class,
            $this->em->find(ProjectionHospitalDimension::class, $hospitalId),
        );
        self::assertNotNull($this->imports->find((int) $secondImport->getId()));
    }

    /**
     * @param string|null $filePath stored (project-relative) source path; a new file under the imports base directory when null
     *
     * @return array{import: Import, importId: int, csvPath: string, hospitalId: int}
     */
    private function arrangeImportWithAllocation(
        string $namePrefix = 'DeleteService',
        ?string $filePath = null,
        ?string $rejectFilePath = null,
    ): array {
        UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);
        $storedPath = $filePath ?? $this->createImportCsvUnderBase('ivena-import-delete-'.bin2hex(random_bytes(8)).'.csv');
        $csvPath = Path::join($this->projectDir(), $storedPath);

        $importProxy = ImportFactory::createOne([
            'name' => $namePrefix.' IT',
            'hospital' => $hospital,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::COMPLETED,
            'filePath' => $storedPath,
            'fileExtension' => 'csv',
            'fileMimeType' => 'text/csv',
            'fileSize' => (int) filesize($csvPath),
            'rowCount' => 1,
            'rowsPassed' => 1,
            'rowsRejected' => null !== $rejectFilePath ? 1 : 0,
            'runCount' => 1,
            'runTime' => 50,
            'rejectFilePath' => $rejectFilePath,
        ]);

        SpecialityFactory::createOne(['name' => 'Delete Speciality']);
        DepartmentFactory::createOne(['name' => 'Delete Department']);
        AssignmentFactory::createOne(['name' => 'Delete Assignment']);
        OccasionFactory::createOne(['name' => 'Delete Occasion']);
        InfectionFactory::createOne(['name' => 'Delete Infection']);
        $raw = IndicationRawFactory::createOne(['name' => 'Delete Raw']);
        $normalized = IndicationNormalizedFactory::createOne(['name' => 'Delete Normalized']);

        AllocationFactory::createOne([
            'import' => $importProxy,
            'hospital' => $hospital,
            'dispatchArea' => $dispatch,
            'state' => $state,
            'indicationRaw' => $raw,
            'indicationNormalized' => $normalized,
        ]);

        $importId = (int) $importProxy->getId();
        self::getContainer()->get(OverviewMaterializedViewsInstaller::class)->ensureInstalled();
        self::getContainer()->get(RebuildAllocationStatsProjectionHandler::class)
            ->__invoke(new RebuildAllocationStatsProjection($importId));

        /** @var Import $import */
        $import = $this->imports->find($importId);

        return ['import' => $import, 'importId' => $importId, 'csvPath' => $csvPath, 'hospitalId' => (int) $hospital->getId()];
    }

    private function arrangeSecondImportForSameHospital(Import $firstImport): Import
    {
        $hospital = $firstImport->getHospital();
        self::assertNotNull($hospital);

        $storedPath = $this->createImportCsvUnderBase('ivena-import-delete-'.bin2hex(random_bytes(8)).'.csv');

        $importProxy = ImportFactory::createOne([
            'name' => 'DeleteKeepB IT',
            'hospital' => $hospital,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::COMPLETED,
            'filePath' => $storedPath,
            'fileExtension' => 'csv',
            'fileMimeType' => 'text/csv',
            'fileSize' => (int) filesize(Path::join($this->projectDir(), $storedPath)),
            'rowCount' => 1,
            'rowsPassed' => 1,
            'rowsRejected' => 0,
            'runCount' => 1,
            'runTime' => 50,
        ]);

        AllocationFactory::createOne([
            'import' => $importProxy,
            'hospital' => $hospital,
            'dispatchArea' => $hospital->getDispatchArea(),
            'state' => $hospital->getState(),
        ]);

        $importId = (int) $importProxy->getId();
        self::getContainer()->get(RebuildAllocationStatsProjectionHandler::class)
            ->__invoke(new RebuildAllocationStatsProjection($importId));

        /** @var Import $import */
        $import = $this->imports->find($importId);
        self::assertInstanceOf(Import::class, $import);

        return $import;
    }

    /**
     * Writes a source file under the imports base directory and returns its stored (project-relative) path.
     */
    private function createImportCsvUnderBase(string $basename): string
    {
        $importsBaseDir = (string) self::getContainer()->getParameter('app.imports_base_dir');
        $absolutePath = Path::join($importsBaseDir, '_tests', getenv('TEST_TOKEN') ?: '0', bin2hex(random_bytes(4)), $basename);
        new Filesystem()->dumpFile($absolutePath, "header1;header2\nvalue1;value2\n");
        $this->writtenFiles[] = $absolutePath;

        return ltrim(str_replace('\\', '/', Path::makeRelative($absolutePath, $this->projectDir())), '/');
    }

    private function writeProjectFile(string $relativePath, string $content): string
    {
        $absolutePath = Path::join($this->projectDir(), $relativePath);
        new Filesystem()->dumpFile($absolutePath, $content);
        $this->writtenFiles[] = $absolutePath;

        return $absolutePath;
    }

    private function projectDir(): string
    {
        return (string) self::getContainer()->getParameter('kernel.project_dir');
    }

    private function countAllocationsForImport(int $importId): int
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(Allocation::class, 'a')
            ->where('a.import = :importId')
            ->setParameter('importId', $importId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function countProjectionRowsForImport(int $importId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM allocation_stats_projection WHERE import_id = :importId',
            ['importId' => $importId],
        );
    }

    private function countBatchRunItemsForImport(int $importId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM import_batch_run_item WHERE import_id = :importId',
            ['importId' => $importId],
        );
    }
}
