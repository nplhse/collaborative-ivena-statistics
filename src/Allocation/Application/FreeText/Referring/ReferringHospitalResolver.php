<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Referring;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Resolves a referring hospital term of one allocation by asking the strategies in the order of their priority
 * (ADR 054, section 7). The first result settles the term; a result that is the receiving hospital itself counts as no
 * result.
 */
final readonly class ReferringHospitalResolver
{
    /**
     * @param iterable<ReferringStrategyInterface> $strategies highest priority first
     */
    public function __construct(
        #[AutowireIterator(ReferringStrategyInterface::TAG)]
        private iterable $strategies,
    ) {
    }

    /**
     * Null when no strategy finds a hospital.
     */
    public function resolve(ReferringTermState $term, ?int $receivingHospitalId, HospitalCatalog $catalog): ?ReferringStrategyResult
    {
        foreach ($this->strategies as $strategy) {
            $result = $strategy->resolve($term, $receivingHospitalId, $catalog);
            if (!$result instanceof ReferringStrategyResult) {
                continue;
            }

            if (null === $result->hospitalId || $result->hospitalId === $receivingHospitalId) {
                return null;
            }

            return $result;
        }

        return null;
    }
}
