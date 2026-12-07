<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssessmentFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Infrastructure\Query\AllocationDuplicateWriter;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class AllocationDuplicateWriterTest extends KernelTestCase
{
    use Factories;

    private AllocationDuplicateWriter $writer;

    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->writer = self::getContainer()->get(AllocationDuplicateWriter::class);
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testDeletesOnlyTheGivenProjectionRowsAllocationsAndAssessments(): void
    {
        [$a, $b, $c] = $this->seedProjectedAllocations(3);
        $assessments = AssessmentFactory::createMany(2);

        self::assertSame(2, $this->writer->deleteProjectionRows([$a, $b]));
        self::assertSame(2, $this->writer->deleteAllocations([$a, $b]));
        self::assertSame(1, $this->writer->deleteAssessments([(int) $assessments[0]->getId()]));
        self::assertSame(0, $this->writer->deleteAllocations([]));

        self::assertSame([$c], $this->ids('allocation_stats_projection'));
        self::assertSame([$c], $this->ids('allocation'));
        self::assertSame([(int) $assessments[1]->getId()], $this->ids('assessment'));
    }

    public function testDeleteOrphanProjectionsKeepsRowsWithAllocation(): void
    {
        [$kept, $orphan] = $this->seedProjectedAllocations(2);
        $this->connection->executeStatement('DELETE FROM allocation WHERE id = ?', [$orphan]);

        self::assertSame(1, $this->writer->deleteOrphanProjections());
        self::assertSame([$kept], $this->ids('allocation_stats_projection'));
    }

    public function testTransactionalCommitsWhenTheOperationReturns(): void
    {
        [$a] = $this->seedProjectedAllocations(1);

        $result = $this->writer->transactional(fn (): int => $this->writer->deleteProjectionRows([$a]));

        self::assertSame(1, $result);
        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame([], $this->ids('allocation_stats_projection'));
    }

    public function testTransactionalRollsBackAndRethrowsWhenTheOperationThrows(): void
    {
        [$a] = $this->seedProjectedAllocations(1);

        try {
            $this->writer->transactional($this->deleteThenFail($a));
            self::fail('The failure was not rethrown.');
        } catch (\RuntimeException $e) {
            self::assertSame('failed', $e->getMessage());
        }

        self::assertFalse($this->connection->isTransactionActive());
        self::assertSame([$a], $this->ids('allocation_stats_projection'));
    }

    /**
     * Deletes the projection row of the allocation, then fails like a broken batch would.
     */
    private function deleteThenFail(int $allocationId): \Closure
    {
        return function () use ($allocationId): int {
            $this->writer->deleteProjectionRows([$allocationId]);

            throw new \RuntimeException('failed');
        };
    }

    /**
     * @return list<int>
     */
    private function seedProjectedAllocations(int $count): array
    {
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $dispatchArea]);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => UserFactory::createOne()]);
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = (int) AllocationFactory::createOne([
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'speciality' => SpecialityFactory::createOne(),
                'department' => DepartmentFactory::createOne(),
                'assignment' => AssignmentFactory::createOne(),
                'indicationRaw' => IndicationRawFactory::createOne(),
                'assessment' => null,
            ])->getId();
        }
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport((int) $import->getId());

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function ids(string $table): array
    {
        return array_map(intval(...), $this->connection->fetchFirstColumn(sprintf('SELECT id FROM %s ORDER BY id', $table)));
    }
}
