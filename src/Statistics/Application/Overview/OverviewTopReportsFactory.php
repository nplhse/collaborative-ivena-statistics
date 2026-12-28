<?php

declare(strict_types=1);

namespace App\Statistics\Application\Overview;

use App\Shared\Application\Locale\ShareFormatter;
use App\Statistics\Application\CellSuppression\CellSuppression;
use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\Overview\Dto\OverviewTopReportCard;
use App\Statistics\Application\Overview\Dto\OverviewTopTableRow;
use App\Statistics\Application\StatisticsPeriodResolver;
use App\Statistics\Application\StatisticsScopeResolver;
use App\Statistics\Application\TopList\TopListRanking;
use App\Statistics\Infrastructure\Query\Overview\OverviewQueryCriteria;
use App\Statistics\Infrastructure\Query\Overview\OverviewTopEntitiesBatchQuery;
use App\Statistics\UI\Http\Navigation\StatisticsNavigationUrlBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class OverviewTopReportsFactory
{
    private const int TOP_LIMIT = 5;

    public function __construct(
        private OverviewTopEntitiesBatchQuery $batchQuery,
        private StatisticsScopeResolver $scopeResolver,
        private StatisticsNavigationUrlBuilder $navigationUrlBuilder,
        private TranslatorInterface $translator,
        private CellSuppressionViewer $cellSuppressionViewer,
        private CellSuppressionLabel $cellSuppressionLabel,
        private ShareFormatter $shareFormatter,
    ) {
    }

    /**
     * @return list<OverviewTopReportCard>
     */
    public function build(Request $request, StatisticsContext $context, int $scopedTotal): array
    {
        $bounds = StatisticsPeriodResolver::resolve($context->filter);
        $scopeCriteria = $this->scopeResolver->resolveCriteria($context);
        $batch = ($this->batchQuery)(
            OverviewQueryCriteria::fromPeriodBounds(
                $bounds,
                $scopeCriteria->hospitalIds,
                $scopeCriteria->dispatchAreaId,
                drawerFilter: $context->drawerFilter,
            ),
            self::TOP_LIMIT + 1, // one more row, so that a card that fills the limit exactly counts as complete
        );

        $ownHospitalIds = $this->cellSuppressionViewer->ownHospitalIds($context->user);
        $cards = [];

        foreach ($this->sections() as $section) {
            $rows = [];
            $rank = 1;
            $denominator = $scopedTotal;
            $sourceRows = [];
            foreach ($batch[$section['batchKey']] as $row) {
                if (OverviewTopEntitiesBatchQuery::PRESENCE_TOTAL_LABEL === $row['label']) {
                    $denominator = $row['count'];
                    continue;
                }
                $sourceRows[] = $row;
            }

            $complete = \count($sourceRows) <= self::TOP_LIMIT;
            $sourceRows = \array_slice($sourceRows, 0, self::TOP_LIMIT);
            $hidden = $this->hiddenRows($sourceRows, $ownHospitalIds, $complete);
            foreach ($sourceRows as $index => $row) {
                $label = TopListRanking::localizeLabel(
                    $row['label'],
                    $this->translator->trans(TopListRanking::UNKNOWN_TRANSLATION_KEY, [], 'statistics'),
                );
                if (isset($hidden[$index])) {
                    $rows[] = new OverviewTopTableRow($rank, $label, 0, '—', $this->cellSuppressionLabel->label($hidden[$index]));
                    ++$rank;

                    continue;
                }

                $count = $row['count'];
                $share = $denominator > 0 ? (float) (100 * $count / $denominator) : 0.0;
                $rows[] = new OverviewTopTableRow($rank, $label, $count, $this->shareFormatter->format($share, $request->getLocale(), short: true));
                ++$rank;
            }

            $cards[] = new OverviewTopReportCard(
                $section['titleTranslationKey'],
                $section['labelColumnTranslationKey'],
                $this->navigationUrlBuilder->build(
                    $request,
                    'app_stats_top_lists_show',
                    ['report' => $section['reportKey']],
                ),
                $section['testId'],
                $rows,
            );
        }

        return $cards;
    }

    /**
     * Small cells hidden from a restricted viewer (#1858). A complete card (no value beyond the limit) lists every
     * value, so its rows add up to the total and a single hidden row gets a complementary one.
     *
     * @param list<array{label: string, count: int, hospitalIds: list<int>}> $rows
     * @param list<int>|null                                                 $ownHospitalIds
     *
     * @return array<int, CellSuppressionReason>
     */
    private function hiddenRows(array $rows, ?array $ownHospitalIds, bool $complete): array
    {
        if (null === $ownHospitalIds) {
            return [];
        }

        $cells = array_map(
            static fn (array $row): array => ['cases' => $row['count'], 'hospitalIds' => $row['hospitalIds']],
            $rows,
        );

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

    /**
     * @return list<array{
     *     reportKey: string,
     *     batchKey: string,
     *     titleTranslationKey: string,
     *     labelColumnTranslationKey: string,
     *     testId: string
     * }>
     */
    private function sections(): array
    {
        return [
            [
                'reportKey' => 'top_specialities',
                'batchKey' => OverviewTopEntitiesBatchQuery::DIMENSION_SPECIALITY,
                'titleTranslationKey' => 'stats.top_lists.top_specialities.label',
                'labelColumnTranslationKey' => 'stats.top_lists.table.speciality',
                'testId' => 'stats-overview-top-specialities',
            ],
            [
                'reportKey' => 'top_departments',
                'batchKey' => OverviewTopEntitiesBatchQuery::DIMENSION_DEPARTMENT,
                'titleTranslationKey' => 'stats.top_lists.top_departments.label',
                'labelColumnTranslationKey' => 'stats.top_lists.table.department',
                'testId' => 'stats-overview-top-departments',
            ],
            [
                'reportKey' => 'top_assignments',
                'batchKey' => OverviewTopEntitiesBatchQuery::DIMENSION_ASSIGNMENT,
                'titleTranslationKey' => 'stats.top_lists.top_assignments.label',
                'labelColumnTranslationKey' => 'stats.top_lists.table.assignment',
                'testId' => 'stats-overview-top-assignments',
            ],
            [
                'reportKey' => 'top_occasions',
                'batchKey' => OverviewTopEntitiesBatchQuery::DIMENSION_OCCASION,
                'titleTranslationKey' => 'stats.top_lists.top_occasions.label',
                'labelColumnTranslationKey' => 'stats.top_lists.table.occasion',
                'testId' => 'stats-overview-top-occasions',
            ],
            [
                'reportKey' => 'top_infections',
                'batchKey' => OverviewTopEntitiesBatchQuery::DIMENSION_INFECTION,
                'titleTranslationKey' => 'stats.top_lists.top_infections.label',
                'labelColumnTranslationKey' => 'stats.top_lists.table.infection',
                'testId' => 'stats-overview-top-infections',
            ],
            [
                'reportKey' => 'top_secondary_diagnoses',
                'batchKey' => OverviewTopEntitiesBatchQuery::DIMENSION_SECONDARY_DIAGNOSIS,
                'titleTranslationKey' => 'stats.top_lists.top_secondary_diagnoses.label',
                'labelColumnTranslationKey' => 'stats.top_lists.table.secondary_diagnosis',
                'testId' => 'stats-overview-top-secondary-indications',
            ],
        ];
    }
}
