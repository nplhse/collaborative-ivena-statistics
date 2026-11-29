<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Navigation;

use App\Allocation\Infrastructure\Repository\DispatchAreaRepository;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Statistics\Application\ComparisonWideningLadder;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\StatisticsQueryKeys;
use Symfony\Component\HttpFoundation\Request;

/**
 * Link for the "widen selection" action of a withheld result (#1857): the first candidate of
 * {@see ComparisonWideningLadder} that the page's own check shows. Drawer filters and other query keys stay.
 */
final readonly class ComparisonWidenUrlBuilder
{
    public function __construct(
        private StatisticsNavigationUrlBuilder $navigationUrlBuilder,
        private DispatchAreaRepository $dispatchAreaRepository,
        private HospitalRepository $hospitalRepository,
    ) {
    }

    /**
     * @param \Closure(StatisticsContext): bool $isWithheld the page's check for one candidate context
     */
    public function build(
        Request $request,
        string $routeName,
        StatisticsContext $context,
        \Closure $isWithheld,
        bool $widenPeriod = true,
    ): ?string {
        $candidates = ComparisonWideningLadder::candidates($context->filter, $this->parentStateId($context->filter), $widenPeriod);

        foreach ($candidates as $candidate) {
            $candidateContext = new StatisticsContext($context->user, $candidate, $context->comparisonFilter, $context->drawerFilter);
            if (!$isWithheld($candidateContext)) {
                return $this->url($request, $routeName, $context->filter, $candidate);
            }
        }

        return null;
    }

    private function parentStateId(StatisticsFilter $filter): ?int
    {
        $state = match (true) {
            StatisticsFilterScope::DispatchArea === $filter->scope && null !== $filter->dispatchAreaId => $this->dispatchAreaRepository->findById($filter->dispatchAreaId)?->getState(),
            StatisticsFilterScope::Hospital === $filter->scope && null !== $filter->hospitalId => $this->hospitalRepository->findById($filter->hospitalId)?->getState(),
            default => null,
        };

        return $state?->getId();
    }

    private function url(Request $request, string $routeName, StatisticsFilter $current, StatisticsFilter $candidate): string
    {
        $replace = [];
        $remove = [];

        if ($candidate->scope !== $current->scope) {
            $remove = StatisticsQueryKeys::REMOVE_SCOPE_DEPENDENT;
            $replace[StatisticsQueryKeys::SCOPE] = StatisticsFilterScope::State === $candidate->scope
                ? StatisticsFilterScope::State->value.':'.(string) $candidate->stateId
                : StatisticsFilterScope::Public->value;
        }

        if ($candidate->period !== $current->period) {
            $remove = [...$remove, ...StatisticsQueryKeys::REMOVE_PERIOD_DEPENDENT];
            $replace[StatisticsQueryKeys::PERIOD] = $candidate->period->value;
            $replace[StatisticsQueryKeys::YEAR] = $candidate->referenceYear;
            $replace[StatisticsQueryKeys::QUARTER] = $candidate->referenceQuarter;
        }

        return $this->navigationUrlBuilder->build($request, $routeName, $replace, $remove);
    }
}
