<?php

declare(strict_types=1);

namespace App\Statistics\Application;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Statistics\AnalysisExplorer\Application\ExplorerLegacyAnalyticsViewMapper;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\DTO\HospitalSummaryData;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticWidget;
use App\Statistics\Application\DTO\StatisticWidgetNavigationTarget;
use App\Statistics\Application\DTO\StatisticWidgetType;
use App\Statistics\Application\DTO\WidgetPayload\SummaryDeckWidgetPayload;
use App\Statistics\Application\DTO\WidgetPayload\WidgetPayloadNormalizer;
use App\Statistics\Infrastructure\Query\Overview\Dto\OverviewDashboardMetricsResult;

final readonly class HospitalSummaryProvider
{
    /** @var list<string> */
    private const array ANALYTICS_REMOVE_KEYS = ['report', 'limit', 'view', 'chart'];

    /** @var array<string, string> AllocationGender::value => Tabler progress-bar class */
    private const array GENDER_BAR_CLASSES = [
        'M' => 'bg-primary',
        'F' => 'bg-pink',
        'X' => 'bg-purple',
    ];

    /** @var array<int, string> AllocationUrgency::value => Tabler progress-bar class */
    private const array URGENCY_BAR_CLASSES = [
        1 => 'bg-red',
        2 => 'bg-yellow',
        3 => 'bg-green',
    ];

    /** @var array<int, string> translation keys for U1–U3 style labels */
    private const array URGENCY_SHORT_LABEL_KEYS = [
        1 => 'stats.overview.hospital_summary.urgency_u1',
        2 => 'stats.overview.hospital_summary.urgency_u2',
        3 => 'stats.overview.hospital_summary.urgency_u3',
    ];

    public function __construct(
        private HospitalSummaryQuery $hospitalSummaryQuery,
        private WidgetPayloadNormalizer $widgetPayloadNormalizer,
        private ExplorerLegacyAnalyticsViewMapper $legacyViewMapper,
        private CellSuppressionLabel $cellSuppressionLabel,
    ) {
    }

    /**
     * @return list<StatisticWidget>
     */
    public function build(StatisticsContext $context, OverviewDashboardMetricsResult $metrics, ?CellSuppressionContext $cells = null): array
    {
        $data = $this->hospitalSummaryQuery->summarize($context, $metrics);

        return [
            $this->summaryDeckWidget($data, $cells),
        ];
    }

    private function summaryDeckWidget(HospitalSummaryData $data, ?CellSuppressionContext $cells): StatisticWidget
    {
        $total = $data->totalAllocationsInPeriod;
        $user = $data->userHospitalsAllocationsInPeriod;
        $percent = $total > 0 ? round(100 * $user / $total, 1) : 0.0;
        $totalHidden = $cells?->reason('scoped_total', $user);

        // #1858: the gender and urgency cells each add up to the total.
        $genderCases = [];
        foreach (AllocationGender::cases() as $case) {
            $genderCases['gender.'.$case->value] = $data->genderCounts[$case->value] ?? 0;
        }
        $genderHidden = $cells?->partition($genderCases) ?? [];
        $genderSegments = [];
        foreach (AllocationGender::cases() as $case) {
            $genderSegments[] = $this->segment(
                self::GENDER_BAR_CLASSES[$case->value] ?? 'bg-secondary',
                $case->label(),
                $data->genderCounts[$case->value] ?? 0,
                $user,
                $genderHidden['gender.'.$case->value] ?? null,
            );
        }

        $urgencyCases = [];
        foreach (AllocationUrgency::cases() as $case) {
            $urgencyCases['urgency.'.$case->value] = $data->urgencyCounts[$case->value] ?? 0;
        }
        $urgencyHidden = $cells?->partition($urgencyCases) ?? [];
        $urgencySegments = [];
        foreach (AllocationUrgency::cases() as $case) {
            $urgencySegments[] = $this->segment(
                self::URGENCY_BAR_CLASSES[$case->value] ?? 'bg-secondary',
                self::URGENCY_SHORT_LABEL_KEYS[$case->value] ?? $case->label(),
                $data->urgencyCounts[$case->value] ?? 0,
                $user,
                $urgencyHidden['urgency.'.$case->value] ?? null,
            );
        }

        return new StatisticWidget(
            StatisticWidgetType::SummaryDeck,
            'hospital_summary_deck',
            $this->widgetPayloadNormalizer->normalize(new SummaryDeckWidgetPayload(
                [
                    'subheaderTranslationKey' => 'stats.overview.hospital_summary.kpi_subheader',
                    'value' => $user,
                    'mutedTranslationKey' => 'stats.overview.hospital_summary.kpi_subline',
                    'totalCount' => $total,
                    'percent' => $percent,
                    'suppressionLabel' => $totalHidden instanceof CellSuppressionReason ? $this->cellSuppressionLabel->label($totalHidden) : null,
                ],
                [
                    'titleTranslationKey' => 'stats.overview.hospital_summary.gender_card_title',
                    'segments' => $genderSegments,
                    'actions' => [
                        new StatisticWidgetNavigationTarget(
                            'stats.nav.overview_gender_to_analysis',
                            'app_stats_analysis_explorer_view',
                            ['view' => $this->legacyViewMapper->slugForLegacyViewKey('gender_distribution')],
                            self::ANALYTICS_REMOVE_KEYS,
                        ),
                    ],
                ],
                [
                    'titleTranslationKey' => 'stats.overview.hospital_summary.urgency_card_title',
                    'segments' => $urgencySegments,
                    'actions' => [
                        new StatisticWidgetNavigationTarget(
                            'stats.nav.overview_urgency_to_analysis',
                            'app_stats_analysis_explorer_view',
                            [
                                'view' => $this->legacyViewMapper->slugForLegacyViewKey('urgency_by_month'),
                                'period' => StatisticsFilterPeriod::AllTime->value,
                            ],
                            self::ANALYTICS_REMOVE_KEYS,
                        ),
                    ],
                ],
                ['showUnscopedHint' => false],
            )),
        );
    }

    /**
     * @return array{barClass: string, labelTranslationKey: string, count: int, percent: float, suppressionLabel: ?string}
     */
    private function segment(string $barClass, string $labelTranslationKey, int $count, int $total, ?CellSuppressionReason $hidden): array
    {
        if ($hidden instanceof CellSuppressionReason) {
            return [
                'barClass' => $barClass,
                'labelTranslationKey' => $labelTranslationKey,
                'count' => 0,
                'percent' => 0.0,
                'suppressionLabel' => $this->cellSuppressionLabel->label($hidden),
            ];
        }

        return [
            'barClass' => $barClass,
            'labelTranslationKey' => $labelTranslationKey,
            'count' => $count,
            'percent' => $total > 0 ? round(100 * $count / $total, 1) : 0.0,
            'suppressionLabel' => null,
        ];
    }
}
