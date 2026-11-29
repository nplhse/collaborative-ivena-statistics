<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller\Insights;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\UI\Http\Controller\AnalysisContextViewModelFactory;
use App\Statistics\UI\Http\Controller\OverviewPeriodViewModelFactory;
use App\Statistics\UI\Http\Controller\StatisticsDataQualityReportFactory;
use App\Statistics\UI\Http\Controller\StatisticsFilterDrawerViewModelFactory;
use App\Statistics\UI\Http\Controller\StatisticsPageViewModelFactory;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use App\User\Domain\Entity\User;
use Symfony\Component\HttpFoundation\Request;

final readonly class InsightsPageChromeFactory
{
    public function __construct(
        private StatisticsPageViewModelFactory $statisticsPageViewModelFactory,
        private OverviewPeriodViewModelFactory $overviewPeriodViewModelFactory,
        private StatisticsDataQualityReportFactory $dataQualityReportFactory,
        private AnalysisContextViewModelFactory $analysisContextViewModelFactory,
        private StatisticsFilterDrawerViewModelFactory $filterDrawerViewModelFactory,
        private StatisticsNavigationUrlBuilder $navigationUrlBuilder,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function templateVars(
        Request $request,
        string $routeName,
        ?User $user,
        StatisticsFilter $filter,
        ?int $indicationId = null,
    ): array {
        $pageViewModel = $this->statisticsPageViewModelFactory->create($request, $routeName, $user, $filter);
        $overviewPeriodViewModel = $this->overviewPeriodViewModelFactory->create($request, $routeName, $filter);
        $dataQualityReport = $this->dataQualityReportFactory->create(
            $filter,
            $user,
            $pageViewModel,
            $overviewPeriodViewModel,
            $indicationId,
        );

        return [
            'dataQualityReport' => $dataQualityReport,
            'statisticsFilter' => $pageViewModel->filter,
            'statsScopeUrls' => $pageViewModel->scopeUrls,
            'statsHospitalUrls' => $pageViewModel->hospitalUrls,
            'cohortScopeChoices' => $pageViewModel->cohortScopeChoices,
            'statsCohortDropdownSelectedName' => $pageViewModel->cohortDropdownSelectedName,
            'statsScopePrimaryMenu' => $pageViewModel->scopePrimaryMenu,
            'statsScopeSecondaryMenu' => $pageViewModel->scopeSecondaryMenu,
            'statsShowScopeSecondaryPicker' => $pageViewModel->showScopeSecondaryPicker,
            'statsScopePrimaryDropdownLabel' => $pageViewModel->scopePrimaryDropdownLabel,
            'statsScopeSecondaryDropdownLabel' => $pageViewModel->scopeSecondaryDropdownLabel,
            'statsPeriodUrls' => $pageViewModel->periodUrls,
            'accessibleHospitals' => $pageViewModel->accessibleHospitals,
            'statsHospitalDropdownSelectedName' => $pageViewModel->hospitalDropdownSelectedName,
            'isLoggedIn' => $pageViewModel->isLoggedIn,
            'statisticsHeadingScope' => $pageViewModel->headingScope,
            'statisticsHeadingPeriod' => $overviewPeriodViewModel->headingLabel,
            'overviewPeriodViewModel' => $overviewPeriodViewModel,
            'statsUseOverviewPeriodControls' => true,
            'statsAnalysisContext' => $this->analysisContextViewModelFactory->create(
                $request,
                $routeName,
                $user,
                $filter,
                $pageViewModel->headingScope,
                $overviewPeriodViewModel->headingLabel,
            ),
        ];
    }

    /**
     * Filter drawer of an Insights page (#1041).
     *
     * @param list<string> $hiddenKeys drawer keys the page does not offer (the subject's own dimension)
     *
     * @return array<string, mixed>
     */
    public function drawerVars(Request $request, string $routeName, array $hiddenKeys = []): array
    {
        return [
            'statsShowFilterDrawer' => true,
            'statsFilterDrawer' => $this->filterDrawerViewModelFactory->create($request, $hiddenKeys),
            'statsFilterDrawerResetUrl' => $this->navigationUrlBuilder->build(
                $request,
                $routeName,
                removeKeys: StatisticsQueryKeys::DRAWER_FILTERS,
            ),
        ];
    }
}
