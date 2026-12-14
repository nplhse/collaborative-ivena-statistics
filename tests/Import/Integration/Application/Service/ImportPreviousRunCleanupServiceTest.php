<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Service;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Contracts\ImportRerunParticipantInterface;
use App\Import\Application\Service\ImportPreviousRunCleanupService;
use App\Import\Application\Service\ImportRelatedDataCleanupService;
use App\Import\Application\Service\ImportRunCommitGuard;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Rerun participants (ADR 050, #2108): called before the removers, in the same transaction.
 * That deletion keeps today's behaviour is covered with the ED visit participant (#2108 step 3).
 */
final class ImportPreviousRunCleanupServiceTest extends DatabaseKernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testParticipantSeesTheEarlierRunsRowsBeforeTheyAreRemoved(): void
    {
        $import = $this->arrangeImportWithAllocations(2);
        $importId = (int) $import->getId();
        $participant = new RecordingRerunParticipant($this->connection);

        $this->cleanupService($participant)->cleanup($import);

        self::assertSame([$importId => 2], $participant->allocationsSeen, 'Called once, while both allocations still exist.');
        self::assertTrue($participant->insideTransaction);
        self::assertSame(0, $this->countAllocations($importId), 'The cleanup removed them afterwards.');
    }

    public function testFailingParticipantStopsTheCleanup(): void
    {
        $import = $this->arrangeImportWithAllocations(2);
        $importId = (int) $import->getId();
        $participant = new RecordingRerunParticipant($this->connection, fail: true);

        try {
            $this->cleanupService($participant)->cleanup($import);
            self::fail('The participant\'s exception must reach the caller.');
        } catch (\RuntimeException $e) {
            self::assertSame('snapshot failed', $e->getMessage());
        }

        self::assertSame(2, $this->countAllocations($importId), 'Nothing is removed when a participant could not keep its data.');
    }

    private function cleanupService(ImportRerunParticipantInterface $participant): ImportPreviousRunCleanupService
    {
        return new ImportPreviousRunCleanupService(
            $this->em,
            self::getContainer()->get(ImportRelatedDataCleanupService::class),
            self::getContainer()->get(ImportRunCommitGuard::class),
            [$participant],
        );
    }

    private function arrangeImportWithAllocations(int $allocations): Import
    {
        UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $dispatch]);
        $import = ImportFactory::createOne([
            'hospital' => $hospital,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::COMPLETED,
            'runCount' => 1,
        ]);
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        AllocationFactory::createMany($allocations, [
            'indicationRaw' => IndicationRawFactory::createOne(),
            'indicationNormalized' => IndicationNormalizedFactory::createOne(),
            'import' => $import,
            'hospital' => $hospital,
            'dispatchArea' => $dispatch,
            'state' => $state,
        ]);

        $stored = self::getContainer()->get(ImportRepository::class)->find((int) $import->getId());
        self::assertInstanceOf(Import::class, $stored);

        return $stored;
    }

    private function countAllocations(int $importId): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM allocation WHERE import_id = ?', [$importId]);
    }
}
