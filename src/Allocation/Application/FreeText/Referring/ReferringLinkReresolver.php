<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Referring;

use App\Allocation\Application\Contracts\HospitalCatalogReaderInterface;
use App\Allocation\Application\Contracts\ReferringLinkStoreInterface;
use App\Allocation\Domain\Enum\ReferringTermDecision;

/**
 * Resolves every stored referring term link again with the current catalog and decisions (ADR 054, section 7), in
 * batches by id, and writes only the links whose result changed; with a term id only the links of that term, as after
 * a decision in the review. Needs no free text.
 */
final readonly class ReferringLinkReresolver
{
    public const int BATCH_SIZE = 5000;

    public function __construct(
        private ReferringLinkStoreInterface $store,
        private HospitalCatalogReaderInterface $catalogReader,
        private ReferringHospitalResolver $resolver,
    ) {
    }

    /**
     * @return array{links: int, changed: int}
     */
    public function run(int $batchSize = self::BATCH_SIZE, ?int $termId = null): array
    {
        $catalog = $this->catalogReader->catalog();
        $links = 0;
        $changed = 0;
        $afterId = 0;

        do {
            $rows = $this->store->linkBatch($afterId, $batchSize, $termId);
            $updates = [];

            foreach ($rows as $row) {
                $afterId = $row['id'];
                ++$links;

                $state = new ReferringTermState(
                    $row['term_id'],
                    $row['term'],
                    null === $row['decision'] ? null : ReferringTermDecision::from($row['decision']),
                    $row['decided_hospital_id'],
                    $row['place'],
                );
                $result = $this->resolver->resolve($state, $row['receiving_hospital_id'], $catalog);
                $hospitalId = $result?->hospitalId;
                $resolvedBy = $result?->resolvedBy->value;

                if ($hospitalId !== $row['resolved_hospital_id'] || $resolvedBy !== $row['resolved_by']) {
                    $updates[] = ['id' => $row['id'], 'resolved_hospital_id' => $hospitalId, 'resolved_by' => $resolvedBy];
                }
            }

            $this->store->updateResolutions($updates);
            $changed += \count($updates);
        } while (\count($rows) === $batchSize);

        return ['links' => $links, 'changed' => $changed];
    }
}
