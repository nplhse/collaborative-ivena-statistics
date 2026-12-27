<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\UI\Http\Controller;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\ClosureAnalytics\Application\ClosureAnalyticsCriteriaFactory;
use App\Statistics\ClosureAnalytics\Application\ClosureDurationLoadService;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsFilter;
use App\Statistics\UI\Http\Controller\StatisticsFilterValueResolver;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** The "Duration" tab of the closure analytics. */
#[IsGranted(UserRole::PARTICIPANT)]
final class ClosureDurationController extends AbstractController
{
    use AssignedScopeRedirectTrait;

    public function __construct(
        private readonly ClosureAnalyticsCriteriaFactory $criteriaFactory,
        private readonly ClosureAnalyticsScopeRedirector $scopeRedirector,
        private readonly ClosurePageVariablesFactory $pageVariables,
        private readonly ClosureAnalyticsChartPayloadFactory $chartPayloadFactory,
        private readonly ClosureDurationLoadService $durationLoadService,
        private readonly ClosureDurationLoadLabeler $durationLoadLabeler,
    ) {
    }

    #[Route('/statistics/closure-analytics/duration', name: 'app_stats_closure_analytics_duration', methods: ['GET'])]
    public function duration(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(ClosureAnalyticsFilterValueResolver::class)] ClosureAnalyticsFilter $closureFilter,
    ): Response {
        $redirect = $this->redirectAssignedScope($request, $user, 'app_stats_closure_analytics_duration');
        if ($redirect instanceof Response) {
            return $redirect;
        }
        $criteria = $this->criteriaFactory->create(
            $user,
            $filter,
            $closureFilter,
        );
        $durationLoad = $this->durationLoadLabeler->label($this->durationLoadService->build($criteria));

        return $this->render('@Statistics/closure_analytics/duration.html.twig', [
            ...$this->pageVariables->createWithTabs($request, $user, $filter, $closureFilter, 'app_stats_closure_analytics_duration', 'duration'),
            'durationLoad' => $durationLoad,
            'chartPayload' => [
                'durationLoad' => $this->chartPayloadFactory->durationLoad($durationLoad),
            ],
        ]);
    }
}
