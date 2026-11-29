<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\Overview\OverviewTopReportsFactory;
use App\Statistics\Application\StatisticsContextFactory;
use App\Statistics\Application\StatisticsDrawerFilterFactory;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsScopeResolver;
use App\Statistics\Infrastructure\Query\ProjectionTimeSeriesQuery;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class OverviewTopReportsController extends AbstractController
{
    public function __construct(
        private readonly StatisticsContextFactory $statisticsContextFactory,
        private readonly StatisticsScopeResolver $statisticsScopeResolver,
        private readonly ProjectionTimeSeriesQuery $timeSeriesQuery,
        private readonly OverviewTopReportsFactory $topReportsFactory,
        private readonly ComparisonPrivacyGate $comparisonPrivacyGate,
        private readonly StatisticsDrawerFilterFactory $drawerFilterFactory,
    ) {
    }

    #[Route('/statistics/overview/top-reports', name: 'app_stats_overview_top_reports', methods: ['GET'])]
    public function frame(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
    ): Response {
        $context = $this->statisticsContextFactory->create($user, $filter, drawerFilter: $this->drawerFilterFactory->fromRequest($request));
        $bounds = StatisticsPeriodResolver::resolve($filter);
        $scopeCriteria = $this->statisticsScopeResolver->resolveCriteria($context);
        if ($this->comparisonPrivacyGate->isWithheld($user, $scopeCriteria, $bounds, $context->drawerFilter)) {
            return $this->render('@Statistics/dashboard/_overview_frame_withheld.html.twig', ['frameId' => 'stats-overview-top-reports']);
        }

        $scopedTotal = $this->timeSeriesQuery->countCreatedInPeriod(
            $bounds->from,
            $bounds->toExclusive,
            $scopeCriteria->hospitalIds,
            $context->drawerFilter,
            $scopeCriteria->dispatchAreaId,
        );

        return $this->render('@Statistics/dashboard/_overview_top_reports_frame.html.twig', [
            'topReportCards' => $this->topReportsFactory->build($request, $context, $scopedTotal),
        ]);
    }
}
