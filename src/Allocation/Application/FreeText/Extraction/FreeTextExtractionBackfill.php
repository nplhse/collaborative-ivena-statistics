<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

use App\Allocation\Application\Contracts\FreeTextBackfillStoreInterface;
use App\Allocation\Application\Contracts\HospitalCatalogReaderInterface;
use App\Allocation\Application\Contracts\ReferringTermRegistryInterface;
use App\Allocation\Application\Contracts\VehicleRegistryInterface;
use App\Allocation\Application\FreeText\Referring\ReferringHospitalResolver;
use App\Allocation\Domain\Enum\ReferringTermDecision;

/**
 * Extracts the stored free texts of allocations that were never extracted or with an older extractor version
 * (ADR 054), in batches by id. Each batch replaces the allocations' vehicle and referring term links, resolves the
 * terms against the catalog and sets their version in one transaction, so a run can stop at any time and be
 * repeated.
 */
final readonly class FreeTextExtractionBackfill
{
    public const int BATCH_SIZE = 5000;

    public function __construct(
        private FreeTextBackfillStoreInterface $store,
        private VehicleRegistryInterface $vehicles,
        private FreeTextFactExtractor $extractor,
        private ReferringTermRegistryInterface $referringTerms,
        private HospitalCatalogReaderInterface $catalogReader,
        private ReferringHospitalResolver $referringResolver,
    ) {
    }

    /**
     * @return array{summary: FreeTextExtractionSummary, created_vehicles: int, created_referring_terms: int}
     */
    public function run(int $batchSize = self::BATCH_SIZE): array
    {
        $this->vehicles->reset();
        $this->referringTerms->reset();
        $catalog = $this->catalogReader->catalog();
        $summary = new FreeTextExtractionSummary();
        $afterId = 0;

        do {
            $rows = $this->store->pendingBatch($afterId, $batchSize, FreeTextFactExtractor::VERSION);
            $allocations = [];
            $links = [];
            $referringLinks = [];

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

                $results = [];
                foreach ($facts->referringTerms as $term) {
                    $state = $this->referringTerms->stateFor($term);
                    if (ReferringTermDecision::REJECTED === $state->decision) {
                        continue;
                    }

                    $result = $this->referringResolver->resolve($state, $row['hospital_id'], $catalog);
                    $results[] = $result;
                    $referringLinks[] = [
                        'allocation_id' => $row['id'],
                        'referring_term_id' => $state->id,
                        'resolved_hospital_id' => $result?->hospitalId,
                        'resolved_by' => $result?->resolvedBy->value,
                    ];
                }
                $summary->addReferringResults($results);
            }

            $this->store->replaceFacts($allocations, $links, FreeTextFactExtractor::VERSION, $referringLinks);
        } while (\count($rows) === $batchSize);

        return [
            'summary' => $summary,
            'created_vehicles' => $this->vehicles->createdCount(),
            'created_referring_terms' => $this->referringTerms->createdCount(),
        ];
    }
}
