<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Contract;

/**
 * Validation samples per hospital for the data pool table on the entry page of the match validation (#1402).
 */
interface ValidationPoolReaderInterface
{
    /**
     * Samples, sampled items, judged items (with a verdict) and the newest sample of each given hospital.
     * Hospitals without a sample are missing from the result.
     *
     * @param list<int> $hospitalIds
     *
     * @return array<int, array{samples: int, items: int, judged: int, latest_sample: \DateTimeImmutable}>
     */
    public function poolOf(array $hospitalIds): array;
}
