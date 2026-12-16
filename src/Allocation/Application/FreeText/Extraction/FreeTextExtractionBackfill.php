<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

use App\Allocation\Application\Contracts\FreeTextBackfillStoreInterface;
use App\Allocation\Application\Contracts\VehicleRegistryInterface;

/**
 * Extracts the stored free texts of allocations that were never extracted or with an older extractor version
 * (ADR 054), in batches by id. Each batch replaces the allocations' vehicle links and sets their version in one
 * transaction, so a run can stop at any time and be repeated.
 */
final readonly class FreeTextExtractionBackfill
{
    public const int BATCH_SIZE = 5000;

    public function __construct(
        private FreeTextBackfillStoreInterface $store,
        private VehicleRegistryInterface $vehicles,
        private FreeTextFactExtractor $extractor,
    ) {
    }

    /**
     * @return array{summary: FreeTextExtractionSummary, created_vehicles: int}
     */
    public function run(int $batchSize = self::BATCH_SIZE): array
    {
        $this->vehicles->reset();
        $summary = new FreeTextExtractionSummary();
        $afterId = 0;

        do {
            $rows = $this->store->pendingBatch($afterId, $batchSize, FreeTextFactExtractor::VERSION);
            $allocations = [];
            $links = [];

            foreach ($rows as $row) {
                $afterId = $row['id'];
                $facts = $this->extractor->extract($row['notes']);
                if (!$facts instanceof FreeTextFacts) {
                    continue;
                }

                $allocations[$row['id']] = ['pathogens' => $facts->pathogenCodes(), 'unknown_pathogen' => $facts->unknownPathogen];
                $summary->add($facts);

                foreach ($facts->callSigns as $position => $occurrence) {
                    $links[] = [
                        'allocation_id' => $row['id'],
                        'vehicle_id' => $this->vehicles->idFor(VehicleKey::forOccurrence($occurrence, $row['dispatch_area_id'])),
                        'position' => $position,
                        'written_prefix' => $occurrence->writtenPrefix?->value,
                    ];
                }
            }

            $this->store->replaceFacts($allocations, $links, FreeTextFactExtractor::VERSION);
        } while (\count($rows) === $batchSize);

        return ['summary' => $summary, 'created_vehicles' => $this->vehicles->createdCount()];
    }
}
