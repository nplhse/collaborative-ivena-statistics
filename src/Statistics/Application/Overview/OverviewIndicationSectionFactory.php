<?php

declare(strict_types=1);

namespace App\Statistics\Application\Overview;

use App\Shared\Application\Locale\ShareFormatter;
use App\Statistics\Application\CellSuppression\CellSuppression;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\Overview\Dto\OverviewIndicationRow;
use App\Statistics\Application\TopDiagnosesQuery;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use Symfony\Component\HttpFoundation\Request;

final readonly class OverviewIndicationSectionFactory
{
    private const int SIDEBAR_TOP_LIMIT = 10;

    private const int DONUT_TOP_LIMIT = 5;

    public function __construct(
        private TopDiagnosesQuery $topDiagnosesQuery,
        private StatisticsNavigationUrlBuilder $navigationUrlBuilder,
        private CellSuppressionLabel $cellSuppressionLabel,
        private ShareFormatter $shareFormatter,
    ) {
    }

    /**
     * @return array{
     *     rows: list<OverviewIndicationRow>,
     *     donut: array{labels: list<string>, values: list<int>},
     *     insightsUrl: string
     * }
     */
    public function build(Request $request, StatisticsContext $context, int $scopedTotal, ?CellSuppressionContext $cells = null): array
    {
        // One more row, so that a list that fills the limit exactly counts as complete.
        $current = $this->topDiagnosesQuery->fetch($context, self::SIDEBAR_TOP_LIMIT + 1, $scopedTotal);
        $complete = \count($current['rows']) <= self::SIDEBAR_TOP_LIMIT;
        $current['rows'] = \array_slice($current['rows'], 0, self::SIDEBAR_TOP_LIMIT);
        $hidden = $this->hiddenRows($current['rows'], $cells?->ownHospitalIds, $complete);

        $rows = [];
        $rank = 1;
        $donutLabels = [];
        $donutValues = [];

        foreach ($current['rows'] as $index => $row) {
            if (isset($hidden[$index])) {
                $rows[] = new OverviewIndicationRow(
                    $rank,
                    $row['label'],
                    0,
                    '—',
                    $row['indicationId'] ?? null,
                    null,
                    $this->cellSuppressionLabel->label($hidden[$index]),
                );
                ++$rank;

                continue;
            }

            $count = $row['count'];
            $total = $current['totalAllocations'];
            $share = $total > 0 ? (float) (100 * $count / $total) : 0.0;
            $rows[] = new OverviewIndicationRow(
                $rank,
                $row['label'],
                $count,
                $this->shareFormatter->format($share, $request->getLocale(), short: true),
                $row['indicationId'] ?? null,
                isset($row['indicationId'])
                    ? $this->navigationUrlBuilder->build(
                        $request,
                        'app_stats_insights_show',
                        [
                            'dimension' => 'indications',
                            'id' => $row['indicationId'],
                        ],
                    )
                    : null,
            );

            if ($rank <= self::DONUT_TOP_LIMIT) {
                $donutLabels[] = $row['label'];
                $donutValues[] = $count;
            }

            ++$rank;
        }

        $otherCount = max(0, $current['totalAllocations'] - array_sum($donutValues));
        if ($otherCount > 0) {
            $donutLabels[] = 'other';
            $donutValues[] = $otherCount;
        }

        return [
            'rows' => $rows,
            'donut' => [
                'labels' => $donutLabels,
                'values' => $donutValues,
            ],
            'insightsUrl' => $this->navigationUrlBuilder->build($request, 'app_stats_insights'),
        ];
    }

    /**
     * Small cells hidden from a restricted viewer (#1858). A complete list (no indication beyond the limit) shows every
     * indication, so its rows add up to the total and a single hidden row gets a complementary one.
     *
     * @param list<array{count: int, hospitalIds: list<int>, ...}> $rows
     * @param list<int>|null                                       $ownHospitalIds
     *
     * @return array<int, CellSuppressionReason>
     */
    private function hiddenRows(array $rows, ?array $ownHospitalIds, bool $complete): array
    {
        if (null === $ownHospitalIds) {
            return [];
        }

        $cells = array_map(static fn (array $row): array => ['cases' => $row['count'], 'hospitalIds' => $row['hospitalIds']], $rows);
        if ($complete) {
            return CellSuppression::partition($cells, $ownHospitalIds);
        }

        $hidden = [];
        foreach ($cells as $index => $cell) {
            $reason = CellSuppression::reason($cell['cases'], $cell['hospitalIds'], $ownHospitalIds);
            if ($reason instanceof CellSuppressionReason) {
                $hidden[$index] = $reason;
            }
        }

        return $hidden;
    }
}
