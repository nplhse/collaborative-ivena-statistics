<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Domain\AnalysisQuery;
use App\Statistics\AnalysisExplorer\Domain\AnalysisViewConfig;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\StatisticsContextFactory;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsScopeResolver;
use App\User\Domain\Entity\User;

final readonly class ExplorerAnalysisQueryFactory
{
    public function __construct(
        private StatisticsContextFactory $statisticsContextFactory,
        private StatisticsScopeResolver $statisticsScopeResolver,
        private ExplorerAnalysisFilterExpander $analysisFilterExpander,
        private ExplorerAnalysisFilterPolicy $analysisFilterPolicy,
        private CellSuppressionViewer $viewer,
    ) {
    }

    public function create(AnalysisViewConfig $config, ?User $user): AnalysisQuery
    {
        $context = $this->statisticsContextFactory->create($user, $config->statisticsFilter);
        $filters = $this->analysisFilterExpander->expand($config->filters);
        $filters = $this->analysisFilterPolicy->excludeAxisDimensions(
            $filters,
            $config->rowAxis,
            $config->columnAxis,
        );

        return new AnalysisQuery(
            dataSourceKey: $config->dataSourceKey,
            metricKeys: $config->metricKeys,
            visualMetricKey: $config->visualMetricKey,
            rowAxis: $config->rowAxis,
            columnAxis: $config->columnAxis,
            scopeCriteria: $this->statisticsScopeResolver->resolveCriteria($context),
            periodBounds: StatisticsPeriodResolver::resolve($config->statisticsFilter),
            hospitalPopulationMode: $config->hospitalPopulationMode,
            filters: $filters,
            referenceHospitalIds: $config->referenceHospitalIds,
            excludedHospitalIds: $this->excludedHospitalIds($config, $user),
            measureKey: $config->measureKey,
        );
    }

    /**
     * In a reference comparison the viewer's other own hospitals are neither references nor part of "other hospitals"
     * (#1859): the pooled rest is foreign hospitals only. Administrators see the whole rest.
     *
     * @return list<int>
     */
    private function excludedHospitalIds(AnalysisViewConfig $config, ?User $user): array
    {
        if ([] === $config->referenceHospitalIds) {
            return [];
        }

        $own = $this->viewer->ownHospitalIds($user);

        return null === $own ? [] : array_values(array_diff($own, $config->referenceHospitalIds));
    }
}
