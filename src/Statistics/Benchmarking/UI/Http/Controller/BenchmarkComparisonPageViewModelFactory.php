<?php

declare(strict_types=1);

namespace App\Statistics\Benchmarking\UI\Http\Controller;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Infrastructure\Repository\DispatchAreaRepository;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Allocation\Infrastructure\Repository\StateRepository;
use App\Statistics\Application\Cohort\HospitalCohortEligibilityChecker;
use App\Statistics\Application\Cohort\HospitalCohortKey;
use App\Statistics\Application\Cohort\HospitalCohortLabelResolver;
use App\Statistics\Application\Cohort\HospitalCohortResolver;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\ScopeChoiceEligibility;
use App\Statistics\Application\StatisticsHospitalScopeLabelResolver;
use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\UI\Application\StatisticsFilterFormChoiceProvider;
use App\Statistics\UI\Http\Controller\StatisticsPageViewModel;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use App\User\Domain\Entity\User;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class BenchmarkComparisonPageViewModelFactory
{
    public function __construct(
        private HospitalRepository $hospitalRepository,
        private HospitalAccessInterface $hospitalAccess,
        private HospitalCohortResolver $hospitalCohortResolver,
        private HospitalCohortEligibilityChecker $hospitalCohortEligibilityChecker,
        private HospitalCohortLabelResolver $hospitalCohortLabelResolver,
        private TranslatorInterface $translator,
        private StatisticsHospitalScopeLabelResolver $hospitalScopeLabelResolver,
        private StatisticsNavigationUrlBuilder $statisticsNavigationUrlBuilder,
        private StatisticsFilterFormChoiceProvider $filterFormChoiceProvider,
        private StateRepository $stateRepository,
        private DispatchAreaRepository $dispatchAreaRepository,
        private ClockInterface $clock,
        private ScopeChoiceEligibility $scopeChoiceEligibility,
    ) {
    }

    public function create(Request $request, string $routeName, ?User $user, StatisticsFilter $filter): StatisticsPageViewModel
    {
        $now = $this->clock->now();
        $defaultYear = $filter->referenceYear ?? (int) $now->format('Y');
        $defaultMonth = $filter->referenceMonth ?? (int) $now->format('n');
        $locale = $request->getLocale();

        $scopeUrls = [
            'public' => $this->statisticsNavigationUrlBuilder->build(
                $request,
                $routeName,
                [StatisticsQueryKeys::COMPARISON_SCOPE => StatisticsFilterScope::Public->value],
                StatisticsQueryKeys::REMOVE_COMPARISON_SCOPE_DEPENDENT,
            ),
            'my_hospitals' => $this->statisticsNavigationUrlBuilder->build(
                $request,
                $routeName,
                [StatisticsQueryKeys::COMPARISON_SCOPE => StatisticsFilterScope::MyHospitals->value],
                StatisticsQueryKeys::REMOVE_COMPARISON_SCOPE_DEPENDENT,
            ),
        ];

        $accessibleHospitals = [];
        $hospitalUrls = [];
        if ($user instanceof User && $this->hospitalAccess->canUseBenchmarkingScope($user)) {
            $accessibleHospitals = $this->hospitalRepository->findAccessibleParticipatingHospitalSummaries($user, HospitalPermission::Benchmarking);
            foreach ($accessibleHospitals as $row) {
                $hospitalUrls[$row['id']] = $this->statisticsNavigationUrlBuilder->build(
                    $request,
                    $routeName,
                    [
                        StatisticsQueryKeys::COMPARISON_SCOPE => StatisticsFilterScope::Hospital->value,
                        StatisticsQueryKeys::COMPARISON_HOSPITAL => $row['id'],
                    ],
                );
            }
        }

        $periodUrls = [
            'last_12_months' => $this->statisticsNavigationUrlBuilder->build(
                $request,
                $routeName,
                [StatisticsQueryKeys::COMPARISON_PERIOD => StatisticsFilterPeriod::Last12Months->value],
                StatisticsQueryKeys::REMOVE_COMPARISON_PERIOD_DEPENDENT,
            ),
            StatisticsFilterPeriod::AllTime->value => $this->statisticsNavigationUrlBuilder->build(
                $request,
                $routeName,
                [StatisticsQueryKeys::COMPARISON_PERIOD => StatisticsFilterPeriod::AllTime->value],
                StatisticsQueryKeys::REMOVE_COMPARISON_PERIOD_DEPENDENT,
            ),
            'year' => $this->statisticsNavigationUrlBuilder->build(
                $request,
                $routeName,
                [
                    StatisticsQueryKeys::COMPARISON_PERIOD => StatisticsFilterPeriod::Year->value,
                    StatisticsQueryKeys::COMPARISON_YEAR => $defaultYear,
                ],
                StatisticsQueryKeys::REMOVE_COMPARISON_MONTH_DEPENDENT,
            ),
            'month' => $this->statisticsNavigationUrlBuilder->build(
                $request,
                $routeName,
                [
                    StatisticsQueryKeys::COMPARISON_PERIOD => StatisticsFilterPeriod::Month->value,
                    StatisticsQueryKeys::COMPARISON_YEAR => $defaultYear,
                    StatisticsQueryKeys::COMPARISON_MONTH => $defaultMonth,
                ],
            ),
            'quarter' => $this->statisticsNavigationUrlBuilder->build(
                $request,
                $routeName,
                [
                    StatisticsQueryKeys::COMPARISON_PERIOD => StatisticsFilterPeriod::Quarter->value,
                    StatisticsQueryKeys::COMPARISON_YEAR => $defaultYear,
                    StatisticsQueryKeys::COMPARISON_QUARTER => (int) ceil($defaultMonth / 3),
                ],
                StatisticsQueryKeys::REMOVE_COMPARISON_MONTH_DEPENDENT,
            ),
        ];

        $cohortScopeChoices = [];
        foreach (HospitalCohortKey::all() as $cohortKey) {
            $cohort = $this->hospitalCohortResolver->resolve($cohortKey);
            if (!$this->hospitalCohortEligibilityChecker->hasMinimumParticipants($cohort)
                || !$this->scopeChoiceEligibility->allowsCohort($user, $cohortKey)) {
                continue;
            }
            $cohortScopeChoices[] = [
                'key' => $cohortKey->value(),
                'label' => $this->hospitalCohortLabelResolver->label($cohortKey, $locale),
                'url' => $this->statisticsNavigationUrlBuilder->build(
                    $request,
                    $routeName,
                    [
                        StatisticsQueryKeys::COMPARISON_SCOPE => StatisticsFilterScope::HospitalCohort->value.':'.$cohortKey->value(),
                    ],
                    StatisticsQueryKeys::REMOVE_COMPARISON_SCOPE_DEPENDENT,
                ),
                'active' => StatisticsFilterScope::HospitalCohort === $filter->scope
                    && $filter->cohortType instanceof HospitalCohortKey
                    && $filter->cohortType->equals($cohortKey),
            ];
        }
        $cohortDropdownSelectedName = null;
        foreach ($cohortScopeChoices as $cohortChoice) {
            if ($cohortChoice['active']) {
                $cohortDropdownSelectedName = $cohortChoice['label'];
                break;
            }
        }

        $eligibleStateRows = $this->filterFormChoiceProvider->eligibleStateRows($user);
        $eligibleDispatchRows = $this->filterFormChoiceProvider->eligibleDispatchAreaRows($user);

        $scopePrimaryMenu = $this->buildScopePrimaryMenu(
            $request,
            $routeName,
            $filter,
            $scopeUrls,
            $eligibleStateRows,
            $eligibleDispatchRows,
            $cohortScopeChoices,
            $user,
            $locale,
        );

        $scopeSecondaryMenu = $this->buildScopeSecondaryMenu(
            $request,
            $routeName,
            $filter,
            $scopeUrls,
            $hospitalUrls,
            $eligibleStateRows,
            $eligibleDispatchRows,
            $cohortScopeChoices,
            $user,
            $accessibleHospitals,
        );

        $myHospitalsDual = $user instanceof User
            && $this->hospitalAccess->canUseBenchmarkingScope($user)
            && \count($accessibleHospitals) > 1
            && (StatisticsFilterScope::MyHospitals === $filter->scope || StatisticsFilterScope::Hospital === $filter->scope);
        $stateDual = StatisticsFilterScope::State === $filter->scope && [] !== $eligibleStateRows;
        $dispatchDual = StatisticsFilterScope::DispatchArea === $filter->scope && [] !== $eligibleDispatchRows;
        $cohortDual = StatisticsFilterScope::HospitalCohort === $filter->scope && [] !== $cohortScopeChoices;
        $showScopeSecondaryPicker = $myHospitalsDual || $stateDual || $dispatchDual || $cohortDual;

        $hospitalDropdownSelectedName = null;
        if (StatisticsFilterScope::Hospital === $filter->scope && null !== $filter->hospitalId) {
            foreach ($accessibleHospitals as $row) {
                if ($row['id'] === $filter->hospitalId) {
                    $hospitalDropdownSelectedName = $row['name'];
                    break;
                }
            }
        }

        $showUnscopedHint = $user instanceof User
            && [] === $accessibleHospitals
            && StatisticsFilterScope::MyHospitals === $filter->scope;

        [$scopePrimaryDropdownLabel, $scopeSecondaryDropdownLabel] = $this->scopeDropdownLabels(
            $filter,
            $user,
            $accessibleHospitals,
            $locale,
            $showScopeSecondaryPicker,
            $showUnscopedHint,
            $hospitalDropdownSelectedName,
        );

        $stateDisplayName = null;
        if (StatisticsFilterScope::State === $filter->scope && null !== $filter->stateId) {
            $stateDisplayName = $this->stateRepository->findById($filter->stateId)?->getName();
        }
        $dispatchDisplayName = null;
        if (StatisticsFilterScope::DispatchArea === $filter->scope && null !== $filter->dispatchAreaId) {
            $dispatchDisplayName = $this->dispatchAreaRepository->findById($filter->dispatchAreaId)?->getName();
        }

        return new StatisticsPageViewModel(
            $filter,
            $scopeUrls,
            $hospitalUrls,
            $cohortScopeChoices,
            $cohortDropdownSelectedName,
            $periodUrls,
            $accessibleHospitals,
            $hospitalDropdownSelectedName,
            $user instanceof User,
            $this->statisticsHeadingScope(
                $filter,
                $user,
                $hospitalDropdownSelectedName,
                $locale,
                $showUnscopedHint,
                \count($accessibleHospitals),
                $stateDisplayName,
                $dispatchDisplayName,
            ),
            $this->statisticsHeadingPeriod($filter, $locale),
            $showUnscopedHint,
            $scopePrimaryMenu,
            $scopeSecondaryMenu,
            $showScopeSecondaryPicker,
            $scopePrimaryDropdownLabel,
            $scopeSecondaryDropdownLabel,
        );
    }

    /**
     * @param array<string, string>                                              $scopeUrls
     * @param list<array{id: int, name: string}>                                 $eligibleStateRows
     * @param list<array{id: int, name: string}>                                 $eligibleDispatchRows
     * @param list<array{key: string, label: string, url: string, active: bool}> $cohortScopeChoices
     *
     * @return list<array{key: string, label: string, url: string, active: bool}>
     */
    private function buildScopePrimaryMenu(
        Request $request,
        string $routeName,
        StatisticsFilter $filter,
        array $scopeUrls,
        array $eligibleStateRows,
        array $eligibleDispatchRows,
        array $cohortScopeChoices,
        ?User $user,
        string $locale,
    ): array {
        $menu = [];
        $menu[] = [
            'key' => 'public',
            'label' => $this->translator->trans('stats.filter.scope.public', [], 'statistics', $locale),
            'url' => $scopeUrls['public'],
            'active' => StatisticsFilterScope::Public === $filter->scope,
        ];

        if ([] !== $eligibleStateRows) {
            $first = $eligibleStateRows[0];
            $menu[] = [
                'key' => 'state_group',
                'label' => $this->translator->trans('stats.filter.scope.state', [], 'statistics', $locale),
                'url' => $this->buildStateScopeUrl($request, $routeName, $first['id']),
                'active' => StatisticsFilterScope::State === $filter->scope,
            ];
        }

        if ([] !== $eligibleDispatchRows) {
            $first = $eligibleDispatchRows[0];
            $menu[] = [
                'key' => 'dispatch_area_group',
                'label' => $this->translator->trans('stats.filter.scope.dispatch_area', [], 'statistics', $locale),
                'url' => $this->buildDispatchAreaScopeUrl($request, $routeName, $first['id']),
                'active' => StatisticsFilterScope::DispatchArea === $filter->scope,
            ];
        }

        if ([] !== $cohortScopeChoices) {
            $first = $cohortScopeChoices[0];
            $menu[] = [
                'key' => 'cohort_group',
                'label' => $this->translator->trans('stats.filter.scope.hospital_cohort', [], 'statistics', $locale),
                'url' => $first['url'],
                'active' => StatisticsFilterScope::HospitalCohort === $filter->scope,
            ];
        }

        if ($user instanceof User && $this->hospitalAccess->canUseMyHospitalsScope($user)) {
            $menu[] = [
                'key' => 'my_hospitals_group',
                'label' => $this->hospitalScopeLabelResolver->groupLabel($user, $locale),
                'url' => $scopeUrls['my_hospitals'],
                'active' => StatisticsFilterScope::MyHospitals === $filter->scope
                    || StatisticsFilterScope::Hospital === $filter->scope,
            ];
        }

        return $menu;
    }

    /**
     * @param array<string, string>                                              $scopeUrls
     * @param list<array{id: int, name: string}>                                 $eligibleStateRows
     * @param list<array{id: int, name: string}>                                 $eligibleDispatchRows
     * @param list<array{key: string, label: string, url: string, active: bool}> $cohortScopeChoices
     * @param array<int, string>                                                 $hospitalUrls
     * @param list<array{id: int, name: string}>                                 $accessibleHospitals
     *
     * @return list<array{label: string, url: string, active: bool}>
     */
    private function buildScopeSecondaryMenu(
        Request $request,
        string $routeName,
        StatisticsFilter $filter,
        array $scopeUrls,
        array $hospitalUrls,
        array $eligibleStateRows,
        array $eligibleDispatchRows,
        array $cohortScopeChoices,
        ?User $user,
        array $accessibleHospitals,
    ): array {
        if (StatisticsFilterScope::State === $filter->scope && [] !== $eligibleStateRows) {
            $menu = [];
            foreach ($eligibleStateRows as $row) {
                $menu[] = [
                    'label' => $row['name'],
                    'url' => $this->buildStateScopeUrl($request, $routeName, $row['id']),
                    'active' => null !== $filter->stateId && $filter->stateId === $row['id'],
                ];
            }

            return $menu;
        }

        if (StatisticsFilterScope::DispatchArea === $filter->scope && [] !== $eligibleDispatchRows) {
            $menu = [];
            foreach ($eligibleDispatchRows as $row) {
                $menu[] = [
                    'label' => $row['name'],
                    'url' => $this->buildDispatchAreaScopeUrl($request, $routeName, $row['id']),
                    'active' => null !== $filter->dispatchAreaId && $filter->dispatchAreaId === $row['id'],
                ];
            }

            return $menu;
        }

        if (StatisticsFilterScope::HospitalCohort === $filter->scope && [] !== $cohortScopeChoices) {
            $menu = [];
            foreach ($cohortScopeChoices as $c) {
                $menu[] = [
                    'label' => $c['label'],
                    'url' => $c['url'],
                    'active' => true === $c['active'],
                ];
            }

            return $menu;
        }

        if ($user instanceof User
            && $this->hospitalAccess->canUseBenchmarkingScope($user)
            && \count($accessibleHospitals) > 1
            && (StatisticsFilterScope::MyHospitals === $filter->scope || StatisticsFilterScope::Hospital === $filter->scope)
        ) {
            $menu = [[
                'label' => $this->translator->trans('stats.filter.hospital.all_hospitals', [], 'statistics'),
                'url' => $scopeUrls['my_hospitals'],
                'active' => StatisticsFilterScope::MyHospitals === $filter->scope,
            ]];
            foreach ($accessibleHospitals as $row) {
                $menu[] = [
                    'label' => $row['name'],
                    'url' => $hospitalUrls[$row['id']] ?? $scopeUrls['my_hospitals'],
                    'active' => StatisticsFilterScope::Hospital === $filter->scope && $filter->hospitalId === $row['id'],
                ];
            }

            return $menu;
        }

        return [];
    }

    /**
     * @param list<array{id: int, name: string}> $accessibleHospitals
     *
     * @return array{0: string, 1: ?string}
     */
    private function scopeDropdownLabels(
        StatisticsFilter $filter,
        ?User $user,
        array $accessibleHospitals,
        string $locale,
        bool $showScopeSecondaryPicker,
        bool $showUnscopedHint,
        ?string $hospitalDropdownSelectedName,
    ): array {
        if (!$showScopeSecondaryPicker) {
            return [
                $this->statisticsHeadingScope(
                    $filter,
                    $user,
                    $hospitalDropdownSelectedName,
                    $locale,
                    $showUnscopedHint,
                    \count($accessibleHospitals),
                    $this->stateNameForFilter($filter),
                    $this->dispatchNameForFilter($filter),
                ),
                null,
            ];
        }

        $hospitalGroupLabel = $this->hospitalScopeLabelResolver->groupLabel($user, $locale);

        $primary = match ($filter->scope) {
            StatisticsFilterScope::Public => $this->translator->trans('stats.filter.scope.public', [], 'statistics', $locale),
            StatisticsFilterScope::State => $this->translator->trans('stats.filter.scope.state', [], 'statistics', $locale),
            StatisticsFilterScope::DispatchArea => $this->translator->trans('stats.filter.scope.dispatch_area', [], 'statistics', $locale),
            StatisticsFilterScope::HospitalCohort => $this->translator->trans('stats.filter.scope.hospital_cohort', [], 'statistics', $locale),
            StatisticsFilterScope::MyHospitals,
            StatisticsFilterScope::Hospital => $hospitalGroupLabel,
        };

        $secondary = match ($filter->scope) {
            StatisticsFilterScope::State => $this->stateNameForFilter($filter)
                ?? $this->translator->trans('stats.filter.scope.choose_region', [], 'statistics', $locale),
            StatisticsFilterScope::DispatchArea => $this->dispatchNameForFilter($filter)
                ?? $this->translator->trans('stats.filter.scope.choose_dispatch_area', [], 'statistics', $locale),
            StatisticsFilterScope::HospitalCohort => $filter->cohortType instanceof HospitalCohortKey
                ? $this->hospitalCohortLabelResolver->label($filter->cohortType, $locale)
                : $this->translator->trans('stats.filter.scope.choose_cohort', [], 'statistics', $locale),
            StatisticsFilterScope::MyHospitals => $this->translator->trans('stats.filter.hospital.all_hospitals', [], 'statistics', $locale),
            StatisticsFilterScope::Hospital => $hospitalDropdownSelectedName
                ?? $this->translator->trans('stats.filter.hospital.choose', [], 'statistics', $locale),
            default => null,
        };

        return [$primary, $secondary];
    }

    private function stateNameForFilter(StatisticsFilter $filter): ?string
    {
        if (StatisticsFilterScope::State !== $filter->scope || null === $filter->stateId) {
            return null;
        }

        return $this->stateRepository->findById($filter->stateId)?->getName();
    }

    private function dispatchNameForFilter(StatisticsFilter $filter): ?string
    {
        if (StatisticsFilterScope::DispatchArea !== $filter->scope || null === $filter->dispatchAreaId) {
            return null;
        }

        return $this->dispatchAreaRepository->findById($filter->dispatchAreaId)?->getName();
    }

    private function buildStateScopeUrl(Request $request, string $routeName, int $stateId): string
    {
        return $this->statisticsNavigationUrlBuilder->build(
            $request,
            $routeName,
            [
                StatisticsQueryKeys::COMPARISON_SCOPE => StatisticsFilterScope::State->value.':'.$stateId,
            ],
            StatisticsQueryKeys::REMOVE_COMPARISON_SCOPE_DEPENDENT,
        );
    }

    private function buildDispatchAreaScopeUrl(Request $request, string $routeName, int $dispatchAreaId): string
    {
        return $this->statisticsNavigationUrlBuilder->build(
            $request,
            $routeName,
            [
                StatisticsQueryKeys::COMPARISON_SCOPE => StatisticsFilterScope::DispatchArea->value.':'.$dispatchAreaId,
            ],
            StatisticsQueryKeys::REMOVE_COMPARISON_SCOPE_DEPENDENT,
        );
    }

    private function statisticsHeadingScope(
        StatisticsFilter $filter,
        ?User $user,
        ?string $hospitalDisplayName,
        string $locale,
        bool $loggedInUserHasNoAccessibleHospitals,
        int $accessibleHospitalCount,
        ?string $stateDisplayName,
        ?string $dispatchDisplayName,
    ): string {
        $hospitalGroupLabel = $this->hospitalScopeLabelResolver->groupLabel($user, $locale);

        if (StatisticsFilterScope::MyHospitals === $filter->scope && $loggedInUserHasNoAccessibleHospitals) {
            return $this->translator->trans('stats.filter.scope.public', [], 'statistics', $locale);
        }

        if (1 === $accessibleHospitalCount && StatisticsFilterScope::Hospital === $filter->scope) {
            return $hospitalGroupLabel;
        }

        return match ($filter->scope) {
            StatisticsFilterScope::Public => $this->translator->trans('stats.filter.scope.public', [], 'statistics', $locale),
            StatisticsFilterScope::MyHospitals => $hospitalGroupLabel,
            StatisticsFilterScope::Hospital => (null !== $hospitalDisplayName && '' !== $hospitalDisplayName)
                ? $this->translator->trans('stats.filter.hospital.named_line', ['name' => $hospitalDisplayName], 'statistics', $locale)
                : $this->translator->trans('stats.filter.hospital.choose', [], 'statistics', $locale),
            StatisticsFilterScope::HospitalCohort => $filter->cohortType instanceof HospitalCohortKey
                ? $this->hospitalCohortLabelResolver->label($filter->cohortType, $locale)
                : $this->translator->trans('stats.filter.scope.hospital_cohort', [], 'statistics', $locale),
            StatisticsFilterScope::State => (null !== $stateDisplayName && '' !== $stateDisplayName)
                ? $stateDisplayName
                : $this->translator->trans('stats.filter.scope.state', [], 'statistics', $locale),
            StatisticsFilterScope::DispatchArea => (null !== $dispatchDisplayName && '' !== $dispatchDisplayName)
                ? $dispatchDisplayName
                : $this->translator->trans('stats.filter.scope.dispatch_area', [], 'statistics', $locale),
        };
    }

    private function statisticsHeadingPeriod(StatisticsFilter $filter, string $locale): string
    {
        $now = $this->clock->now();

        return match ($filter->period) {
            StatisticsFilterPeriod::Last12Months => $this->translator->trans('stats.filter.period.last_12_months', [], 'statistics', $locale),
            StatisticsFilterPeriod::AllTime => $this->translator->trans('stats.filter.period.all', [], 'statistics', $locale),
            StatisticsFilterPeriod::Year => (string) ($filter->referenceYear ?? $now->format('Y')),
            StatisticsFilterPeriod::Quarter => $this->translator->trans(
                'stats.dashboard.heading.quarter',
                [
                    'quarter' => (string) ($filter->referenceQuarter ?? (int) ceil((int) $now->format('n') / 3)),
                    'year' => (string) ($filter->referenceYear ?? $now->format('Y')),
                ],
                'statistics',
                $locale,
            ),
            StatisticsFilterPeriod::Month => $this->statisticsHeadingMonthPeriod($filter, $locale),
        };
    }

    private function statisticsHeadingMonthPeriod(StatisticsFilter $filter, string $locale): string
    {
        $now = $this->clock->now();
        $year = $filter->referenceYear ?? (int) $now->format('Y');
        $month = $filter->referenceMonth ?? (int) $now->format('n');
        $month = max(1, min(12, $month));
        $midMonth = new \DateTimeImmutable(sprintf('%04d-%02d-15 12:00:00', $year, $month));

        $pattern = 'LLLL yyyy';
        $formatted = \IntlDateFormatter::formatObject($midMonth, $pattern, $locale);
        if (false !== $formatted && '' !== $formatted) {
            return $formatted;
        }

        return sprintf('%04d-%02d', $year, $month);
    }
}
