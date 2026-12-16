<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Referring;

use App\Allocation\Domain\Enum\ReferringResolution;
use App\Allocation\Domain\Enum\ReferringTermDecision;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Priority 1: the decision of the review. An assigned hospital wins; a place resolves like strategy 4 with that
 * place; a rejected term resolves to nothing. An open term goes on to the next strategy.
 *
 * @psalm-suppress UnusedClass Wired via the allocation.referring_strategy tag.
 */
#[AsTaggedItem(priority: 400)]
final readonly class DecisionStrategy implements ReferringStrategyInterface
{
    #[\Override]
    public function resolve(ReferringTermState $term, ?int $receivingHospitalId, HospitalCatalog $catalog): ?ReferringStrategyResult
    {
        return match ($term->decision) {
            null => null,
            ReferringTermDecision::HOSPITAL => new ReferringStrategyResult($term->hospitalId, ReferringResolution::DECISION),
            ReferringTermDecision::REJECTED => new ReferringStrategyResult(null, ReferringResolution::DECISION),
            ReferringTermDecision::PLACE => new ReferringStrategyResult(
                PlaceWithoutReceivingStrategy::singleHospital($catalog->hospitalsAt($term->place ?? ''), $receivingHospitalId),
                ReferringResolution::DECISION,
            ),
        };
    }
}
