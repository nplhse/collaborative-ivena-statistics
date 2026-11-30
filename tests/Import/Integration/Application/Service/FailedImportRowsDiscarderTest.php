<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Service;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\DTO\FailedImportRowsAction;
use App\Import\Application\DTO\ImportRunContext;
use App\Import\Application\Service\FailedImportRowsDiscarder;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportRunReasonCode;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\Contract\ClosureRebuildRequestInterface;
use App\Statistics\Application\Contract\MaterializedViewRefresherInterface;
use App\Statistics\Infrastructure\MaterializedView\StatisticsMaterializedViewGroups;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Component\Filesystem\Filesystem;

final class FailedImportRowsDiscarderTest extends DatabaseKernelTestCase
{
    private Connection $connection;
    private Hospital $hospital;
    private User $user;

    /** @var list<string> directories a test wrote source files to */
    private array $writtenDirs = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);

        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $this->user = UserFactory::createOne(['username' => 'discard-failed-rows']);
        $this->hospital = HospitalFactory::createOne(['name' => 'Discard Hospital', 'state' => $state, 'dispatchArea' => $dispatchArea]);
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        IndicationRawFactory::createOne();
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->writtenDirs);
        $this->writtenDirs = [];

        parent::tearDown();
    }

    public function testCandidatesListAFailedImportWithItsRowsForDiscarding(): void
    {
        $id = $this->failedImportWithRows(2, withSourceFile: true);
        $this->completedImportWithRows(1);

        $candidates = $this->discarder()->candidates();

        self::assertCount(1, $candidates);
        self::assertSame($id, $candidates[0]->importId);
        self::assertSame('Discard Hospital', $candidates[0]->hospitalName);
        self::assertSame(2, $candidates[0]->allocations);
        self::assertSame(FailedImportRowsAction::Discard, $candidates[0]->action());
    }

    public function testCandidateIsKeptWhenTheSourceFileIsMissing(): void
    {
        $this->failedImportWithRows(1, withSourceFile: false);

        $candidates = $this->discarder()->candidates();

        self::assertSame(FailedImportRowsAction::KeepSourceMissing, $candidates[0]->action());
    }

    public function testCandidateIsKeptWhenTheLastRunFailedBeforeProcessing(): void
    {
        $id = $this->failedImportWithRows(1, withSourceFile: true);
        $lifecycle = self::getContainer()->get(ImportRunLifecycle::class);
        $run = $lifecycle->register($id, ImportRunTrigger::Console);
        $lifecycle->fail(new ImportRunContext($id, $run->getId(), false), ImportRunReasonCode::MissingImportPermission);

        $candidates = $this->discarder()->candidates();

        self::assertSame(FailedImportRowsAction::KeepLastSuccessfulRun, $candidates[0]->action());
    }

    public function testCandidatesListOlderImportsToReprocessAfterRowsWereReplaced(): void
    {
        $olderId = $this->completedImportWithRows(1);
        $this->connection->update('import', ['created_at' => '2025-01-01 00:00:00'], ['id' => $olderId]);
        $id = $this->failedImportWithRows(1, withSourceFile: true);
        $this->connection->update('import', ['rows_deduplicated_replaced' => 1, 'created_at' => '2025-06-01 00:00:00'], ['id' => $id]);

        $candidates = $this->discarder()->candidates();

        self::assertSame([$olderId], $candidates[0]->importsToReprocess);
    }

    public function testDiscardRemovesTheAllocationsOfTheFailedImportOnly(): void
    {
        $id = $this->failedImportWithRows(2, withSourceFile: true);
        $keptId = $this->completedImportWithRows(1);
        $discarder = $this->discarder();
        $candidates = $discarder->candidates();

        $discarded = $discarder->discard($candidates);

        self::assertSame([$id], $discarded);
        self::assertSame(0, $this->countAllocations($id));
        self::assertSame(1, $this->countAllocations($keptId));
    }

    public function testDiscardKeepsTheRejectsOfTheFailedImport(): void
    {
        $id = $this->failedImportWithRows(2, withSourceFile: true);
        $this->connection->insert('import_reject', ['import_id' => $id, 'line_number' => 3, 'messages' => '[]', 'row' => '{}', 'created_at' => '2026-01-01 00:00:00']);
        $discarder = $this->discarder();
        $candidates = $discarder->candidates();

        $discarder->discard($candidates);

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM import_reject WHERE import_id = ?', [$id]));
    }

    public function testNoCandidateIsLeftAfterTheRowsWereDiscarded(): void
    {
        $this->failedImportWithRows(2, withSourceFile: true);
        $this->completedImportWithRows(1);
        $discarder = $this->discarder();
        $discarder->discard($discarder->candidates());

        $candidates = $discarder->candidates();

        self::assertSame([], $candidates);
    }

    public function testDiscardKeepsTheRowsOfACandidateThatIsKept(): void
    {
        $id = $this->failedImportWithRows(1, withSourceFile: false);
        $discarder = $this->discarder();
        $candidates = $discarder->candidates();

        $discarded = $discarder->discard($candidates);

        self::assertSame([], $discarded);
        self::assertSame(1, $this->countAllocations($id));
    }

    public function testDiscardRemovesTheProjectionRowsOfTheFailedImportOnly(): void
    {
        $id = $this->failedImportWithRows(2, withSourceFile: true);
        $keptId = $this->completedImportWithRows(1);
        $this->rebuildProjection($id, $keptId);
        self::assertSame(2, $this->countProjectionRows($id), 'precondition');
        $this->recordFollowUps();
        $discarder = $this->discarder();
        $candidates = $discarder->candidates();

        $discarder->discard($candidates);

        self::assertSame(0, $this->countProjectionRows($id));
        self::assertSame(1, $this->countProjectionRows($keptId));
    }

    public function testDiscardRequestsTheClosureVolumeRebuildAndLeavesTheOverviewViewsWhileTheHospitalKeepsRows(): void
    {
        $id = $this->failedImportWithRows(2, withSourceFile: true);
        $keptId = $this->completedImportWithRows(1);
        $this->rebuildProjection($id, $keptId);
        [$rebuildRequests, $refreshes] = $this->recordFollowUps();
        $discarder = $this->discarder();
        $candidates = $discarder->candidates();

        $discarder->discard($candidates);

        self::assertSame([['volume', (int) $this->hospital->getId()]], $rebuildRequests->calls);
        self::assertSame([], $refreshes->calls, 'The hospital keeps rows, so the overview views stay as they are.');
    }

    public function testDiscardRefreshesTheOverviewViewsWhenAHospitalLeavesTheStatistics(): void
    {
        $id = $this->failedImportWithRows(1, withSourceFile: true);
        $this->rebuildProjection($id);
        self::assertSame(1, $this->countProjectionRows($id), 'precondition');
        [, $refreshes] = $this->recordFollowUps();
        $discarder = $this->discarder();
        $candidates = $discarder->candidates();

        $discarder->discard($candidates);

        self::assertSame(0, $this->countProjectionRows($id));
        self::assertSame([[StatisticsMaterializedViewGroups::OVERVIEW]], $refreshes->calls);
    }

    private function discarder(): FailedImportRowsDiscarder
    {
        return self::getContainer()->get(FailedImportRowsDiscarder::class);
    }

    private function failedImportWithRows(int $rows, bool $withSourceFile): int
    {
        $import = ImportFactory::createOne([
            'hospital' => $this->hospital,
            'createdBy' => $this->user,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::FAILED,
            'filePath' => $withSourceFile ? $this->writeSourceFile() : 'var/imports/_tests/missing-source.csv',
        ]);
        $this->createAllocations($import, $rows);

        return (int) $import->getId();
    }

    private function completedImportWithRows(int $rows): int
    {
        $import = ImportFactory::createOne([
            'hospital' => $this->hospital,
            'createdBy' => $this->user,
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::COMPLETED,
        ]);
        $this->createAllocations($import, $rows);

        return (int) $import->getId();
    }

    private function createAllocations(Import $import, int $rows): void
    {
        AllocationFactory::createMany($rows, [
            'import' => $import,
            'hospital' => $this->hospital,
            'assessment' => null,
            'infection' => null,
            'occasion' => null,
            'secondaryTransport' => null,
            'indicationNormalized' => null,
        ]);
    }

    private function writeSourceFile(): string
    {
        $base = (string) self::getContainer()->getParameter('app.imports_base_dir');
        $projectDir = (string) self::getContainer()->getParameter('kernel.project_dir');
        $dir = $base.'/_tests/discard-failed/'.bin2hex(random_bytes(4));
        self::assertTrue(mkdir($dir, 0775, true));
        $this->writtenDirs[] = $dir;
        $path = $dir.'/source.csv';
        self::assertNotFalse(file_put_contents($path, "header\n"));

        return ltrim(substr($path, \strlen($projectDir)), '/');
    }

    private function rebuildProjection(int ...$importIds): void
    {
        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);
        foreach ($importIds as $importId) {
            $rebuilder->rebuildForImport($importId);
        }
    }

    /**
     * Replaces the closure rebuild requests and the view refresher with recorders. Call before the discarder is fetched.
     *
     * @return array{object{calls: list<array{string, ?int}>}, object{calls: list<list<string>>}}
     */
    private function recordFollowUps(): array
    {
        $rebuildRequests = new class implements ClosureRebuildRequestInterface {
            /** @var list<array{string, ?int}> */
            public array $calls = [];

            public function requestAnalysis(?int $hospitalId, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): bool
            {
                $this->calls[] = ['analysis', $hospitalId];

                return true;
            }

            public function requestVolume(?int $hospitalId, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): void
            {
                $this->calls[] = ['volume', $hospitalId];
            }

            public function unconsumed(?int $hospitalId): array
            {
                return [];
            }

            public function retryFailed(?int $hospitalId): int
            {
                return 0;
            }
        };
        $refreshes = new class implements MaterializedViewRefresherInterface {
            /** @var list<list<string>> */
            public array $calls = [];

            public function refresh(array $groups = [], ?bool $concurrently = null): array
            {
                $this->calls[] = $groups;

                return [];
            }
        };

        self::getContainer()->set(ClosureRebuildRequestInterface::class, $rebuildRequests);
        self::getContainer()->set(MaterializedViewRefresherInterface::class, $refreshes);

        return [$rebuildRequests, $refreshes];
    }

    private function countProjectionRows(int $importId): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM allocation_stats_projection WHERE import_id = ?', [$importId]);
    }

    private function countAllocations(int $importId): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM allocation WHERE import_id = ?', [$importId]);
    }
}
