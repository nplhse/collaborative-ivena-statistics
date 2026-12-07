<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Doubles;

use App\Statistics\Application\Contract\AllocationDuplicateWriterInterface;

/**
 * Spy for the side effects: records the transaction boundaries and deletes in order.
 */
final class RecordingAllocationDuplicateWriter implements AllocationDuplicateWriterInterface
{
    /** @var list<string> */
    public array $events = [];

    /** @var list<list<int>> */
    public array $deletedAllocationBatches = [];

    /** @var list<list<int>> */
    public array $deletedAssessmentBatches = [];

    public function __construct(
        private readonly int $deletedOrphans,
        private readonly bool $failOnDeleteAllocations,
    ) {
    }

    #[\Override]
    public function transactional(\Closure $operation): mixed
    {
        $this->events[] = 'begin';

        try {
            $result = $operation();
        } catch (\Throwable $e) {
            $this->events[] = 'rollBack';

            throw $e;
        }

        $this->events[] = 'commit';

        return $result;
    }

    #[\Override]
    public function deleteProjectionRows(array $allocationIds): int
    {
        $this->events[] = 'deleteProjectionRows';

        return \count($allocationIds);
    }

    #[\Override]
    public function deleteAllocations(array $allocationIds): int
    {
        $this->events[] = 'deleteAllocations';
        if ($this->failOnDeleteAllocations) {
            throw new \RuntimeException('delete failed');
        }

        $this->deletedAllocationBatches[] = $allocationIds;

        return \count($allocationIds);
    }

    #[\Override]
    public function deleteAssessments(array $assessmentIds): int
    {
        $this->deletedAssessmentBatches[] = $assessmentIds;

        return \count($assessmentIds);
    }

    #[\Override]
    public function deleteOrphanProjections(): int
    {
        $this->events[] = 'deleteOrphanProjections';

        return $this->deletedOrphans;
    }
}
