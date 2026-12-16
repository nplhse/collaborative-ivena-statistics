<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Referring;

use App\Allocation\Domain\Enum\ReferringResolution;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Priority 4: the term is the place of several catalog hospitals; without the receiving hospital exactly one is left.
 * The only strategy that depends on the allocation.
 *
 * @psalm-suppress UnusedClass Wired via the allocation.referring_strategy tag.
 */
#[AsTaggedItem(priority: 100)]
final readonly class PlaceWithoutReceivingStrategy implements ReferringStrategyInterface
{
    #[\Override]
    public function resolve(ReferringTermState $term, ?int $receivingHospitalId, HospitalCatalog $catalog): ?ReferringStrategyResult
    {
        $place = $catalog->placeOf($term->term);
        $hospitals = null === $place ? [] : $catalog->hospitalsAt($place);
        if (\count($hospitals) < 2) {
            return null;
        }

        $hospitalId = self::singleHospital($hospitals, $receivingHospitalId);

        return null === $hospitalId ? null : new ReferringStrategyResult($hospitalId, ReferringResolution::PLACE_WITHOUT_RECEIVING);
    }

    /**
     * The one hospital of the place that is not the receiving hospital; null when none or several are left.
     *
     * @param list<int> $hospitals
     */
    public static function singleHospital(array $hospitals, ?int $receivingHospitalId): ?int
    {
        $left = array_values(array_filter($hospitals, static fn (int $id): bool => $id !== $receivingHospitalId));

        return 1 === \count($left) ? $left[0] : null;
    }
}
