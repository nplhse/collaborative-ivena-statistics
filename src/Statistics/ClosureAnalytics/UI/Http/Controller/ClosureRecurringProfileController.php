<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\UI\Http\Controller;

use App\Shared\Application\DataTable\DataTablePreferenceService;
use App\Shared\UI\Http\DataTablePreferenceQueryState;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\ClosureAnalytics\Application\ClosureAnalyticsCriteriaFactory;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsFilter;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureProfileListQuery;
use App\Statistics\ClosureAnalytics\UI\Twig\ClosureRecurringProfileTableColumns;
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
use Symfony\UX\Pagination\PaginatorInterface;

/** The "Profiles" tab of the closure analytics; ClosureProfileController shows one profile. */
#[IsGranted(UserRole::PARTICIPANT)]
final class ClosureRecurringProfileController extends AbstractController
{
    use AssignedScopeRedirectTrait;

    public function __construct(
        private readonly ClosureAnalyticsCriteriaFactory $criteriaFactory,
        private readonly ClosureAnalyticsScopeRedirector $scopeRedirector,
        private readonly ClosurePageVariablesFactory $pageVariables,
        private readonly PaginatorInterface $paginator,
        private readonly DataTablePreferenceService $dataTablePreferences,
        private readonly ClosureRecurringProfileTableColumns $recurringProfileTableColumns,
        private readonly ClosureProfileListQuery $profiles,
    ) {
    }

    #[Route('/statistics/closure-analytics/profiles', name: 'app_stats_closure_analytics_profiles', methods: ['GET'])]
    public function profiles(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(ClosureAnalyticsFilterValueResolver::class)] ClosureAnalyticsFilter $closureFilter,
    ): Response {
        $redirect = $this->redirectAssignedScope($request, $user, 'app_stats_closure_analytics_profiles');
        if ($redirect instanceof Response) {
            return $redirect;
        }
        $criteria = $this->criteriaFactory->create(
            $user,
            $filter,
            $closureFilter,
        );
        $showHospital = \count($criteria->scope->hospitalIds ?? []) > 1;
        $schema = $this->recurringProfileTableColumns->preferenceSchema();
        $queryPreferences = DataTablePreferenceQueryState::fromRequest(
            $request,
            'profilesColumns',
            'profilesColumnOrder',
            ClosureRecurringProfileTableState::LIMIT_PARAM,
        );
        $preferences = $this->dataTablePreferences->resolve(
            $user,
            $schema,
            $queryPreferences->visibleColumns,
            $queryPreferences->columnOrder,
            $queryPreferences->pageSize,
        );
        $tableState = ClosureRecurringProfileTableState::fromRequest(
            $request,
            $preferences->pageSize,
            $preferences->sortBy,
            $preferences->orderBy,
        );
        // One query builds the full list; rows and total both come from it.
        $profileRows = $this->profiles->recurringGroupRows($criteria, $tableState->toTableQuery());
        $recurringProfiles = $this->paginator
            ->fromCallbacks(
                static fn (int $offset, int $limit): array => \array_slice($profileRows, $offset, $limit),
                static fn (): int => \count($profileRows),
            )
            ->perPage(max(1, $tableState->limit))
            ->pageParameter(ClosureRecurringProfileTableState::PAGE_PARAM)
            ->paginate($tableState->page);

        return $this->render('@Statistics/closure_analytics/profiles.html.twig', [
            ...$this->pageVariables->createWithTabs($request, $user, $filter, $closureFilter, 'app_stats_closure_analytics_profiles', 'profiles'),
            'recurringProfiles' => $recurringProfiles,
            'recurringProfileTable' => $tableState,
            'recurringProfileColumns' => ClosureRecurringProfileTableColumns::columns($showHospital),
            'recurringProfilePreferences' => $preferences,
            'recurringProfilePreferenceKey' => $schema->key,
            'recurringProfilePreferencesPersisted' => $user instanceof User,
        ]);
    }
}
