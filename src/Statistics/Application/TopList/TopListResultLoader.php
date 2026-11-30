<?php

declare(strict_types=1);

namespace App\Statistics\Application\TopList;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\ComparisonScopeResolver;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\StatisticsContextFactory;
use App\Statistics\Application\StatisticsDrawerFilterFactory;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsScopeResolver;
use App\User\Domain\Entity\User;
use Symfony\Component\HttpFoundation\Request;

final readonly class TopListResultLoader
{
    public function __construct(
        private StatisticsContextFactory $statisticsContextFactory,
        private StatisticsDrawerFilterFactory $statisticsDrawerFilterFactory,
        private ComparisonScopeResolver $comparisonScopeResolver,
        private TopListComparisonAssembler $topListComparisonAssembler,
        private ComparisonPrivacyGate $comparisonPrivacyGate,
        private StatisticsScopeResolver $statisticsScopeResolver,
        private CellSuppressionViewer $cellSuppressionViewer,
    ) {
    }

    public function load(
        Request $request,
        ?User $user,
        StatisticsFilter $filter,
        TopListDefinitionInterface $definition,
        TopListLimit $limit,
        bool $compare,
    ): TopListResolvedResult {
        $drawerFilter = $this->statisticsDrawerFilterFactory->fromRequest($request);
        $context = $this->statisticsContextFactory->create($user, $filter, drawerFilter: $drawerFilter);
        $ownHospitalIds = $this->cellSuppressionViewer->ownHospitalIds($user);
        $rankingA = $definition->fetchRanking($context, $limit->queryLimit())->withCellSuppression($ownHospitalIds);
        $comparisonFilter = $this->comparisonScopeResolver->resolve(
            $request,
            $user,
            $filter,
            HospitalPermission::Statistics,
        );

        $withheld = $this->isWithheld($context, $definition);

        $comparison = null;
        if ($compare) {
            $contextB = $this->statisticsContextFactory->create(
                $user,
                $comparisonFilter,
                drawerFilter: $drawerFilter,
            );
            $rankingB = $definition->fetchRanking($contextB, $limit->queryLimit())->withCellSuppression($ownHospitalIds);
            $comparison = $this->topListComparisonAssembler->assemble($rankingA, $rankingB);
            // #1857: in comparison mode each side must pass the rule.
            $withheld = $withheld || $this->isWithheld($contextB, $definition);
        }

        return new TopListResolvedResult($rankingA, $comparisonFilter, $comparison, $context, $withheld);
    }

    /**
     * Whether the comparison rule withholds this list for the context's viewer, scope, period and drawer (#1857).
     */
    public function isWithheld(StatisticsContext $context, TopListDefinitionInterface $definition): bool
    {
        return $this->comparisonPrivacyGate->isWithheld(
            $context->user,
            $this->statisticsScopeResolver->resolveCriteria($context),
            StatisticsPeriodResolver::resolve($context->filter),
            $context->drawerFilter,
            null,
            $definition->requiredProjectionColumn(),
        );
    }
}
