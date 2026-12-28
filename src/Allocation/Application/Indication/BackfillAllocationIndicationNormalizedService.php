<?php

declare(strict_types=1);

namespace App\Allocation\Application\Indication;

use App\Allocation\Application\Contracts\IndicationNormalizedBackfillStoreInterface;

/**
 * Copies normalized indication IDs from indication_raw onto allocation rows and keeps raw.normalized in sync with raw.target.
 */
final readonly class BackfillAllocationIndicationNormalizedService
{
    public function __construct(
        private IndicationNormalizedBackfillStoreInterface $store,
    ) {
    }

    /**
     * The imports whose projection rows a rebuild after the backfill has to refresh.
     *
     * @return list<int> ascending
     */
    public function importIdsWithAllocations(): array
    {
        return $this->store->importIdsWithAllocations();
    }

    public function run(bool $dryRun = false, bool $syncRawNormalizedFromTarget = true, bool $backfillAllocations = true): BackfillAllocationIndicationNormalizedResult
    {
        $rawSynced = 0;
        $primaryUpdated = 0;
        $secondaryUpdated = 0;

        if ($syncRawNormalizedFromTarget) {
            $rawSynced = $this->store->countOrUpdateRawNormalizedFromTarget($dryRun);
        }

        if ($backfillAllocations) {
            $primaryUpdated = $this->store->countOrUpdateAllocationPrimary($dryRun);
            $secondaryUpdated = $this->store->countOrUpdateAllocationSecondary($dryRun);
        }

        return new BackfillAllocationIndicationNormalizedResult(
            $rawSynced,
            $primaryUpdated,
            $secondaryUpdated,
        );
    }

    /**
     * Brings all rows of one raw indication to its approved match, also rows that already have another one (#3456).
     */
    public function runForIndicationRawId(int $indicationRawId): BackfillAllocationIndicationNormalizedResult
    {
        $this->store->syncRawNormalizedFromTargetForRawId($indicationRawId);
        $primaryUpdated = $this->store->updateAllocationPrimaryForRawId($indicationRawId);
        $secondaryUpdated = $this->store->updateAllocationSecondaryForRawId($indicationRawId);
        $mciCasesUpdated = $this->store->updateMciCasesForRawId($indicationRawId);
        $projectionUpdated = $this->store->updateProjectionForRawId($indicationRawId);

        return new BackfillAllocationIndicationNormalizedResult(
            1,
            $primaryUpdated,
            $secondaryUpdated,
            $projectionUpdated,
            $mciCasesUpdated,
        );
    }
}
