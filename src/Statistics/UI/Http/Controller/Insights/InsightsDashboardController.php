<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller\Insights;

use App\Allocation\Application\Explore\ExploreShowUrlResolver;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\IndicationDashboard\IndicationDashboardService;
use App\Statistics\Application\IndicationDashboard\IndicationSubjectResolver;
use App\Statistics\Application\IndicationGroup\IndicationGroupMemberCompareService;
use App\Statistics\Application\Insights\InsightDimensionKey;
use App\Statistics\Application\Insights\InsightDimensionRegistry;
use App\Statistics\Application\StatisticsContextFactory;
use App\Statistics\Application\StatisticsDrawerFilterFactory;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\Application\StatisticsScopeResolver;
use App\Statistics\Application\StatisticsSourceDataProbe;
use App\Statistics\Application\TimeSeries\TimeSeriesDataLevels;
use App\Statistics\Application\TimeSeries\TimeSeriesGrainResolver;
use App\Statistics\UI\Http\Controller\IndicationDashboardChartPayloadFactory;
use App\Statistics\UI\Http\Controller\IndicationGroupComparePickerViewModelFactory;
use App\Statistics\UI\Http\Controller\InsightComparePickerViewModelFactory;
use App\Statistics\UI\Http\Controller\StatisticsFilterValueResolver;
use App\Statistics\UI\Http\Controller\StatisticsPublicScopeRedirector;
use App\Statistics\UI\Http\Navigation\ComparisonWidenUrlBuilder;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Contracts\Translation\TranslatorInterface;

final class InsightsDashboardController extends AbstractController
{
    public function __construct(
        private readonly InsightDimensionRegistry $registry,
        private readonly IndicationDashboardService $dashboardService,
        private readonly IndicationSubjectResolver $subjectResolver,
        private readonly IndicationGroupMemberCompareService $memberCompareService,
        private readonly StatisticsContextFactory $statisticsContextFactory,
        private readonly StatisticsScopeResolver $statisticsScopeResolver,
        private readonly StatisticsPublicScopeRedirector $publicScopeRedirector,
        private readonly InsightsPageChromeFactory $chromeFactory,
        private readonly IndicationDashboardChartPayloadFactory $chartPayloadFactory,
        private readonly InsightComparePickerViewModelFactory $comparePickerViewModelFactory,
        private readonly IndicationGroupComparePickerViewModelFactory $groupComparePickerViewModelFactory,
        private readonly ExploreShowUrlResolver $exploreShowUrlResolver,
        private readonly StatisticsNavigationUrlBuilder $navigationUrlBuilder,
        private readonly TranslatorInterface $translator,
        private readonly ComparisonPrivacyGate $comparisonPrivacyGate,
        private readonly ComparisonWidenUrlBuilder $comparisonWidenUrlBuilder,
        private readonly StatisticsDrawerFilterFactory $drawerFilterFactory,
        private readonly CellSuppressionViewer $cellSuppressionViewer,
        private readonly StatisticsSourceDataProbe $sourceDataProbe,
        private readonly TimeSeriesDataLevels $dataLevels,
    ) {
    }

    #[Route(
        '/statistics/insights/{dimension}/{id}',
        name: 'app_stats_insights_show',
        requirements: [
            'dimension' => 'indications|indication-groups|specialities|assignments|departments|occasions|infections|secondary-transports',
            'id' => '\d+',
        ],
        methods: ['GET'],
    )]
    public function __invoke(
        Request $request,
        string $dimension,
        int $id,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
    ): Response {
        $dimensionKey = InsightDimensionKey::tryFrom($dimension);
        if (!$dimensionKey instanceof InsightDimensionKey) {
            throw $this->createNotFoundException('Insight dimension not found.');
        }

        $publicRedirect = $this->publicScopeRedirector->maybeRedirectPayload($request, $filter);
        if (null !== $publicRedirect) {
            return $this->redirectToRoute('app_stats_insights_show', array_merge(
                $publicRedirect['query'],
                ['dimension' => $dimensionKey->value, 'id' => $id],
            ));
        }

        $provider = $this->registry->get($dimensionKey);
        $subject = $provider->resolve($id);
        if (!$subject instanceof \App\Statistics\Application\Insights\InsightSubject) {
            throw $this->createNotFoundException('Insight value not found.');
        }

        // #1041: the drawer narrows the subject and its baseline; the subject's own dimension is not offered.
        $hiddenDrawerKeys = $dimensionKey->coveredDrawerKeys();
        $drawerFilter = $this->drawerFilterFactory->fromRequest($request, $hiddenDrawerKeys);
        $context = $this->statisticsContextFactory->create($user, $filter, drawerFilter: $drawerFilter);
        $scope = $this->statisticsScopeResolver->resolveCriteria($context);
        $period = StatisticsPeriodResolver::resolve($filter);
        $comparisonWithheld = $this->comparisonPrivacyGate->isWithheld($user, $scope, $period, $drawerFilter, $subject->population);

        $result = $this->dashboardService->buildForInsight(
            $subject,
            $scope,
            $period,
            TimeSeriesGrainResolver::resolve($filter->period),
            $provider->disabledInsightIds(),
            $drawerFilter,
            $comparisonWithheld ? CellSuppressionContext::none() : $this->cellSuppressionViewer->context($user),
        );

        if (InsightDimensionKey::IndicationGroups === $dimensionKey && !$result instanceof \App\Statistics\Application\IndicationDashboard\DTO\IndicationDashboardResult) {
            return $this->render('@Statistics/indication_group/empty.html.twig', [
                'groupName' => $subject->label,
            ]);
        }

        if (!$result instanceof \App\Statistics\Application\IndicationDashboard\DTO\IndicationDashboardResult) {
            throw $this->createNotFoundException('Insight value not found.');
        }

        $memberRows = [];
        $comparePresets = [];
        if (InsightDimensionKey::IndicationGroups === $dimensionKey) {
            $indicationSubject = $this->subjectResolver->resolveGroup($id);
            if ($indicationSubject instanceof \App\Statistics\Application\IndicationDashboard\IndicationSubject) {
                $memberRows = $this->memberCompareService->buildMemberRows(
                    $indicationSubject,
                    $scope,
                    $period,
                    $drawerFilter,
                    $comparisonWithheld ? CellSuppressionContext::none() : $this->cellSuppressionViewer->context($user),
                );
                $compareMemberRows = $this->memberCompareService->buildComparePickerRows($indicationSubject, $memberRows);
                $memberRows = array_map(function (array $row) use ($request): array {
                    $row['insightUrl'] = $this->navigationUrlBuilder->build($request, 'app_stats_insights_show', [
                        'dimension' => InsightDimensionKey::Indications->value,
                        'id' => $row['indicationId'],
                    ]);

                    return $row;
                }, $memberRows);
                foreach ($this->groupComparePickerViewModelFactory->createPresets($compareMemberRows) as $preset) {
                    $comparePresets[] = [
                        'label' => $preset['labelB'],
                        'url' => $this->navigationUrlBuilder->build(
                            $request,
                            'app_stats_insights_compare',
                            [
                                StatisticsQueryKeys::SUBJECT_A_DIMENSION => $subject->dimension->value,
                                StatisticsQueryKeys::SUBJECT_A_ID => $subject->id,
                                StatisticsQueryKeys::SUBJECT_B_DIMENSION => InsightDimensionKey::Indications->value,
                                StatisticsQueryKeys::SUBJECT_B_ID => $preset['indicationId'],
                            ],
                            ['dimension', 'id'],
                        ),
                    ];
                }
            }
        }

        $catalogClass = $provider->entityFqcn();
        $catalogUrl = null !== $subject->publicId && '' !== $subject->publicId
            ? $this->exploreShowUrlResolver->resolveUrlForClass($catalogClass, $subject->publicId)
            : null;
        $topListKey = $dimensionKey->topListKey();

        $indicationIdForQuality = InsightDimensionKey::Indications === $dimensionKey ? $id : null;
        $chrome = $this->chromeFactory->templateVars($request, 'app_stats_insights_show', $user, $filter, $indicationIdForQuality);
        $dimensionLabel = $this->translator->trans($provider->labelTranslationKey(), [], 'statistics');
        $referenceDetailA = $dimensionLabel.' · '.$chrome['statisticsHeadingScope'].' · '.$chrome['statisticsHeadingPeriod'];

        return $this->render('@Statistics/insights/dashboard.html.twig', array_merge(
            $chrome,
            $this->chromeFactory->drawerVars($request, 'app_stats_insights_show', $hiddenDrawerKeys),
            [
                'dashboard' => $result,
                'comparisonWithheld' => $comparisonWithheld,
                'caseCountIncomplete' => !$comparisonWithheld && $this->dataLevels->isIncomplete($scope, $period, $this->cellSuppressionViewer->context($user)),
                'emptySelection' => !$comparisonWithheld && 0 === $result->metrics->totalIndication ? [
                    'hasSourceData' => $this->sourceDataProbe->hasSourceData($user, $filter),
                    'canImport' => $this->sourceDataProbe->canImport($user),
                ] : null,
                'dashboardUrl' => $this->navigationUrlBuilder->build($request, 'app_stats_dashboard', removeKeys: ['dimension', 'id']),
                'comparisonWidenUrl' => $comparisonWithheld ? $this->comparisonWidenUrlBuilder->build(
                    $request,
                    'app_stats_insights_show',
                    $context,
                    fn (StatisticsContext $candidate): bool => $this->comparisonPrivacyGate->isWithheld(
                        $user,
                        $this->statisticsScopeResolver->resolveCriteria($candidate),
                        StatisticsPeriodResolver::resolve($candidate->filter),
                        $candidate->drawerFilter,
                        $subject->population,
                    ),
                ) : null,
                'chartPayload' => $this->chartPayloadFactory->create($result),
                'dimensionKey' => $dimensionKey,
                'provider' => $provider,
                'subject' => $subject,
                'memberRows' => $memberRows,
                'comparePresets' => $comparePresets,
                'comparePicker' => $provider->supportsCompare()
                    ? $this->comparePickerViewModelFactory->create(
                        $request,
                        $subject,
                        null,
                        $filter,
                        $subject->label,
                        $referenceDetailA,
                    )
                    : null,
                'statsShowCompareLaunchButton' => $provider->supportsCompare(),
                'statsIndicationCatalogUrl' => $catalogUrl,
                'statsIndicationTopListUrl' => null !== $topListKey
                    ? $this->navigationUrlBuilder->build($request, 'app_stats_top_lists_show', ['report' => $topListKey])
                    : null,
                'isochroneOriginMapUrl' => $this->navigationUrlBuilder->build(
                    $request,
                    'app_stats_isochrone_origin_map',
                    ['indicationId' => null, 'groupId' => null],
                    // The map reads the drawer keys of its URL (#1041), except the ones this page does not offer.
                    $hiddenDrawerKeys,
                ),
            ],
        ));
    }
}
