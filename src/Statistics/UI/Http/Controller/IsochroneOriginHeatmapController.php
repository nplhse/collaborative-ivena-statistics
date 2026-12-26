<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Allocation\Application\Geo\DTO\DispatchAreaGeoSnapshot;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Application\Insights\InsightDimensionKey;
use App\Statistics\Application\Insights\InsightDimensionRegistry;
use App\Statistics\Application\Insights\InsightPopulationFilter;
use App\Statistics\Application\IsochroneOriginMap\Dto\IsochroneOriginHeatmapView;
use App\Statistics\Application\IsochroneOriginMap\IsochroneOriginHeatmapAssembler;
use App\Statistics\Application\StatisticsContextFactory;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsQueryValue;
use App\Statistics\Application\StatisticsScopeResolver;
use App\Statistics\CaseFlow\Application\CaseFlowPrivacySuppressor;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowMode;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowDispatchAreaMatch;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowOriginDistributionQuery;
use App\Statistics\CaseFlow\Infrastructure\Query\Dto\CaseFlowOriginRow;
use App\Statistics\GeographicMap\Application\DTO\GeographicMapLayer;
use App\Statistics\GeographicMap\Application\GeographicMapPayloadBuilder;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class IsochroneOriginHeatmapController extends AbstractController
{
    public function __construct(
        private readonly StatisticsContextFactory $statisticsContextFactory,
        private readonly StatisticsScopeResolver $statisticsScopeResolver,
        private readonly IsochroneOriginHeatmapAssembler $assembler,
        private readonly InsightDimensionRegistry $insightDimensionRegistry,
        private readonly CaseFlowOriginDistributionQuery $originDistributionQuery,
        private readonly CaseFlowPrivacySuppressor $privacySuppressor,
        private readonly GeographicMapPayloadBuilder $geographicMapPayloadBuilder,
        private readonly CellSuppressionViewer $cellSuppressionViewer,
    ) {
    }

    #[Route('/statistics/widgets/isochrone-origin-map', name: 'app_stats_isochrone_origin_map', methods: ['GET'])]
    public function frame(
        Request $request,
        #[CurrentUser] ?User $user,
        #[ValueResolver(StatisticsFilterValueResolver::class)] StatisticsFilter $filter,
        #[ValueResolver(StatisticsDrawerFilterValueResolver::class)] StatisticsDrawerFilter $drawerFilter,
    ): Response {
        $context = $this->statisticsContextFactory->create($user, $filter);
        $scope = $this->statisticsScopeResolver->resolveCriteria($context);
        $period = StatisticsPeriodResolver::resolve($filter);
        $insightsWidget = $this->isInsightsWidget($request);
        $population = $this->resolvePopulation($request);

        // #1041: the embedding page decides whether its drawer applies by keeping or removing the keys in the URL.
        $heatmap = $this->assembler->build(
            $filter,
            $scope,
            $period,
            null,
            $drawerFilter->departmentWasClosed,
            $drawerFilter,
            $population,
        );

        $mapPayload = null;
        if ($insightsWidget && $heatmap instanceof IsochroneOriginHeatmapView) {
            $mapPayload = $this->buildInsightsMapPayload($heatmap, $period, $scope, $population, $drawerFilter, $this->cellSuppressionViewer->ownHospitalIds($user));
        }

        return $this->render('@Statistics/isochrone_origin_map/_frame.html.twig', [
            'heatmap' => $heatmap,
            'mapPayload' => $mapPayload,
            'showOriginLayers' => $insightsWidget && $heatmap instanceof IsochroneOriginHeatmapView,
        ]);
    }

    private function isInsightsWidget(Request $request): bool
    {
        $dimension = StatisticsQueryValue::text($request->query, 'dimension');

        return '' !== $dimension && null !== StatisticsQueryValue::positiveInt($request->query, 'id');
    }

    private function resolvePopulation(Request $request): ?InsightPopulationFilter
    {
        $dimension = StatisticsQueryValue::text($request->query, 'dimension');
        $id = StatisticsQueryValue::positiveInt($request->query, 'id');
        if ('' === $dimension || null === $id) {
            return null;
        }

        $dimensionKey = InsightDimensionKey::tryFrom($dimension);
        if (!$dimensionKey instanceof InsightDimensionKey) {
            // #1796: an unknown dimension is dropped silently, as if none was given.
            return null;
        }

        $subject = $this->insightDimensionRegistry->get($dimensionKey)->resolve($id);
        if (!$subject instanceof \App\Statistics\Application\Insights\InsightSubject) {
            return InsightPopulationFilter::indications([]);
        }

        return $subject->population;
    }

    /**
     * @param list<int>|null $ownHospitalIds the viewer's own hospitals; null for administrators
     *
     * @return array<string, mixed>
     */
    private function buildInsightsMapPayload(
        IsochroneOriginHeatmapView $heatmap,
        StatisticsPeriodBounds $period,
        StatisticsScopeCriteria $scope,
        ?InsightPopulationFilter $population,
        StatisticsDrawerFilter $drawerFilter,
        ?array $ownHospitalIds,
    ): array {
        $originRows = $this->originDistributionQuery->fetch(
            $period->from,
            $period->toExclusive,
            $scope,
            null,
            $drawerFilter,
            CaseFlowDispatchAreaMatch::Related,
            $population,
        );
        $originTotal = array_sum(array_map(
            static fn (CaseFlowOriginRow $row): int => $row->caseCount,
            $originRows,
        ));

        return $this->geographicMapPayloadBuilder->build(
            CaseFlowMode::HospitalOrigin,
            $this->privacySuppressor->buildMapFeatures(
                $originRows,
                $originTotal,
                static fn (int $dispatchAreaId): string => DispatchAreaGeoSnapshot::keyFor($dispatchAreaId),
                $ownHospitalIds,
            ),
            [],
            $heatmap,
            true,
            compactEnabledLayers: [
                GeographicMapLayer::IsochroneBands,
                GeographicMapLayer::HospitalPin,
            ],
        );
    }
}
