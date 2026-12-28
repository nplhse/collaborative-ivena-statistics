<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Referring;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * One way to resolve a referring hospital term to a catalog hospital (ADR 054, section 7). The resolver asks the
 * strategies by their tag priority, highest first; the first one that returns a result settles the term.
 */
#[AutoconfigureTag(self::TAG)]
interface ReferringStrategyInterface
{
    public const string TAG = 'allocation.referring_strategy';

    /**
     * Null when this strategy cannot settle the term; the next strategy is asked.
     */
    public function resolve(ReferringTermState $term, ?int $receivingHospitalId, HospitalCatalog $catalog): ?ReferringStrategyResult;
}
