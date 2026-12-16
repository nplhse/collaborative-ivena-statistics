<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Referring;

use App\Allocation\Domain\Enum\ReferringResolution;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Priority 2: a word of the term occurs in the name of exactly one catalog hospital; generic words do not count.
 *
 * @psalm-suppress UnusedClass Wired via the allocation.referring_strategy tag.
 */
#[AsTaggedItem(priority: 300)]
final readonly class CatalogNameStrategy implements ReferringStrategyInterface
{
    #[\Override]
    public function resolve(ReferringTermState $term, ?int $receivingHospitalId, HospitalCatalog $catalog): ?ReferringStrategyResult
    {
        $hospitalId = $catalog->hospitalByName($term->term);

        return null === $hospitalId ? null : new ReferringStrategyResult($hospitalId, ReferringResolution::CATALOG_NAME);
    }
}
