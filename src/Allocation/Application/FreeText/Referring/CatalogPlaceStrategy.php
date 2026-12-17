<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Referring;

use App\Allocation\Domain\Enum\ReferringResolution;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Priority 3: a word of the term is the place of the address of exactly one catalog hospital.
 *
 * @psalm-suppress UnusedClass Wired via the allocation.referring_strategy tag.
 */
#[AsTaggedItem(priority: 200)]
final readonly class CatalogPlaceStrategy implements ReferringStrategyInterface
{
    #[\Override]
    public function resolve(ReferringTermState $term, ?int $receivingHospitalId, HospitalCatalog $catalog): ?ReferringStrategyResult
    {
        $place = $catalog->placeOf($term->term);
        $hospitals = null === $place ? [] : $catalog->hospitalsAt($place);

        return 1 === \count($hospitals) ? new ReferringStrategyResult($hospitals[0], ReferringResolution::CATALOG_PLACE) : null;
    }
}
