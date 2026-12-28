<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\Retention;

use App\Allocation\Domain\Entity\Hospital;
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
use App\Import\Application\Message\DeleteExpiredImportRawDataMessage;
use App\Import\Application\Service\ImportFileSharing;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Query\ImportQualityQuery;
use App\Import\Infrastructure\Repository\ImportRejectRepository;
use App\Import\Infrastructure\Retention\ImportRawDataRetention;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Raw data retention of imports (#1574) with explicit dates: 12 months, "now" 2028-03-01 12:00, so every import
 * uploaded before 2027-03-01 12:00 is due.
 */
final class ImportRawDataRetentionTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private const string NOW = '2028-03-01 12:00:00';

    /** @var list<string> */
    private array $writtenFiles = [];

    private Hospital $hospital;

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime(self::NOW);
        $admin = UserFactory::createOne(['username' => 'retention-admin']);
        $state = StateFactory::createOne(['createdBy' => $admin]);
        $area = DispatchAreaFactory::createOne(['state' => $state, 'createdBy' => $admin]);
        foreach ([SpecialityFactory::class, DepartmentFactory::class, AssignmentFactory::class, OccasionFactory::class, InfectionFactory::class, IndicationRawFactory::class, IndicationNormalizedFactory::class] as $factory) {
            $factory::createOne(['createdBy' => $admin]);
        }
        $this->hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $area, 'createdBy' => $admin]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->writtenFiles);
        parent::tearDown();
    }

    public function testOnlyRawDataOlderThanThePeriodGoesAndAllocationsAndCountsStay(): void
    {
        $old = $this->import('2026-06-01 10:00:00', rejects: 2);
        $justDue = $this->import('2027-03-01 11:59:59', rejects: 1);
        $notYet = $this->import('2027-03-01 12:00:00', rejects: 1);
        $running = $this->import('2026-06-01 10:00:00', ImportStatus::RUNNING, rejects: 1);
        $reasonsBefore = $this->qualityQuery()->reasonCountsOfImport($old)->toArray();

        $result = $this->retention()->run();

        self::assertSame(['imports' => 2, 'files_deleted' => 4, 'reject_rows_deleted' => 3], $result->metrics());
        self::assertSame([$old, $justDue], $result->importIds);
        foreach ([$old, $justDue] as $removed) {
            self::assertSame([0, false, false, self::NOW], $this->rawState($removed), 'import '.$removed.' lost its raw data');
        }
        foreach ([$notYet, $running] as $kept) {
            self::assertSame([1, true, true, null], $this->rawState($kept), 'import '.$kept.' keeps its raw data');
        }

        self::assertSame(4, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM allocation'), 'allocations stay');
        self::assertSame(
            ['row_count' => 3, 'rows_passed' => 1, 'rows_rejected' => 2],
            $this->connection()->fetchAssociative('SELECT row_count, rows_passed, rows_rejected FROM import WHERE id = ?', [$old]),
            'the import keeps its counts',
        );
        self::assertSame($reasonsBefore, $this->qualityQuery()->reasonCountsOfImport($old)->toArray(), 'the reject reasons stay as counts');
        self::assertSame(
            ['retention_period' => '12M', 'imports' => 2, 'files' => 4, 'reject_rows_deleted' => 3],
            array_intersect_key($this->intentMetadata(), ['retention_period' => true, 'imports' => true, 'files' => true, 'reject_rows_deleted' => true]),
        );
        self::assertSame('nothing_due', $this->retention()->run()->skipReason, 'a second pass finds nothing');
    }

    public function testASharedSourceFileStaysWhileAnImportWithRawDataUsesIt(): void
    {
        $shared = $this->file('csv');
        $old = $this->import('2026-06-01 10:00:00', filePath: $shared);
        $new = $this->import('2027-06-01 10:00:00', filePath: $shared);

        $result = $this->retention()->run();

        self::assertSame([$old], $result->importIds);
        self::assertSame(['imports' => 1, 'files_deleted' => 1, 'reject_rows_deleted' => 0], $result->metrics(), 'only the reject file of the old import goes');
        self::assertSame([0, true, false, self::NOW], $this->rawState($old), 'the old import loses its raw data, the shared file stays');
        self::assertSame([0, true, true, null], $this->rawState($new));
    }

    public function testASourceFileSharedOnlyWithinThePassIsDeletedOnce(): void
    {
        $shared = $this->file('csv');
        $first = $this->import('2026-06-01 10:00:00', filePath: $shared);
        $second = $this->import('2026-07-01 10:00:00', filePath: $shared);

        $result = $this->retention()->run();

        self::assertSame([$first, $second], $result->importIds);
        self::assertSame(['imports' => 2, 'files_deleted' => 3, 'reject_rows_deleted' => 0], $result->metrics(), 'one shared source file and two reject files');
        self::assertSame([0, false, false, self::NOW], $this->rawState($first));
        self::assertSame([0, false, false, self::NOW], $this->rawState($second));
    }

    public function testNothingIsRemovedWithoutAutoPurge(): void
    {
        $import = $this->import('2026-06-01 10:00:00', rejects: 1);

        self::assertSame('disabled', $this->retention(autoPurge: false)->run()->skipReason);
        self::assertSame([1, true, true, null], $this->rawState($import));
    }

    public function testAPreviewChangesNothing(): void
    {
        $import = $this->import('2026-06-01 10:00:00', rejects: 1);

        self::assertSame([$import], $this->retention()->run(dryRun: true)->importIds);
        self::assertSame([1, true, true, null], $this->rawState($import));
    }

    public function testTheScheduledJobSkipsWhileAutoPurgeIsOffByDefault(): void
    {
        $import = $this->import('2026-06-01 10:00:00', rejects: 1);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeleteExpiredImportRawDataMessage());

        self::assertSame([1, true, true, null], $this->rawState($import));
    }

    private function retention(bool $autoPurge = true): ImportRawDataRetention
    {
        $container = self::getContainer();

        return new ImportRawDataRetention(
            $container->get(Connection::class),
            $container->get(EntityManagerInterface::class),
            $this->qualityQuery(),
            $container->get(ImportRejectRepository::class),
            $container->get(ImportFileStorage::class),
            $container->get(ImportFileSharing::class),
            $container->get(AuditContext::class),
            $container->get(ClockInterface::class),
            $autoPurge,
            '12M',
        );
    }

    /** An allocation import with a source file, a reject file, rejected rows and one allocation. */
    private function import(string $createdAt, ImportStatus $status = ImportStatus::PARTIAL, int $rejects = 0, ?string $filePath = null): int
    {
        $import = ImportFactory::createOne([
            'hospital' => $this->hospital,
            'type' => ImportType::ALLOCATION,
            'status' => $status,
            'filePath' => $filePath ?? $this->file('csv'),
            'rejectFilePath' => $this->file('rejects.csv'),
            'rowCount' => 1 + $rejects,
            'rowsPassed' => 1,
            'rowsRejected' => $rejects,
            'createdAt' => new \DateTimeImmutable($createdAt),
            'createdBy' => $this->hospital->getCreatedBy(),
        ]);
        AllocationFactory::createOne(['import' => $import, 'hospital' => $this->hospital, 'dispatchArea' => $this->hospital->getDispatchArea(), 'state' => $this->hospital->getState(), 'indicationRaw' => IndicationRawFactory::random(), 'indicationNormalized' => IndicationNormalizedFactory::random()]);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        for ($line = 0; $line < $rejects; ++$line) {
            $reject = new ImportReject();
            $reject->setImport($import);
            $reject->setLineNumber($line + 2);
            $reject->setMessages(['[alter] This value should be between 0 and 130.']);
            $reject->setRow(['alter' => '200']);
            $entityManager->persist($reject);
        }
        $entityManager->flush();

        return (int) $import->getId();
    }

    private function file(string $extension): string
    {
        $container = self::getContainer();
        $absolutePath = Path::join((string) $container->getParameter('app.imports_base_dir'), '_tests', getenv('TEST_TOKEN') ?: '0', bin2hex(random_bytes(6)).'.'.$extension);
        new Filesystem()->dumpFile($absolutePath, "a;b\n1;2\n");
        $this->writtenFiles[] = $absolutePath;

        return ltrim(Path::makeRelative($absolutePath, (string) $container->getParameter('kernel.project_dir')), '/');
    }

    /**
     * @return array{int, bool, bool, ?string} rejected rows, source file kept, reject file kept, removal time
     */
    private function rawState(int $importId): array
    {
        $storage = self::getContainer()->get(ImportFileStorage::class);
        $row = $this->connection()->fetchAssociative('SELECT file_path, reject_file_path, raw_data_removed_at FROM import WHERE id = ?', [$importId]);
        self::assertIsArray($row);

        return [
            (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM import_reject WHERE import_id = ?', [$importId]),
            $storage->exists($row['file_path']),
            $storage->exists($row['reject_file_path']),
            $row['raw_data_removed_at'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function intentMetadata(): array
    {
        $metadata = json_decode((string) $this->connection()->fetchOne("SELECT metadata FROM audit_log WHERE intent = 'import.raw_data.retention_deleted' ORDER BY id DESC LIMIT 1"), true);
        self::assertIsArray($metadata);
        self::assertIsArray($metadata['intent_metadata'] ?? null);

        return $metadata['intent_metadata'];
    }

    private function qualityQuery(): ImportQualityQuery
    {
        $query = self::getContainer()->get(ImportQualityQuery::class);
        self::assertInstanceOf(ImportQualityQuery::class, $query);

        return $query;
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
