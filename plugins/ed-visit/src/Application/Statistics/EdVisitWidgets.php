<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Statistics;

use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\StatisticsPolicy;
use App\Statistics\Contract\Widget\DistributionResult;
use App\Statistics\Contract\Widget\FigureResult;
use App\Statistics\Contract\Widget\GroupedStatisticResult;
use App\Statistics\Contract\Widget\RankingResult;
use App\Statistics\Contract\Widget\StatisticResult;
use App\Statistics\Contract\Widget\StatisticsWidget;
use App\Statistics\Contract\Widget\StatisticsWidgetProviderInterface;
use App\Statistics\Contract\Widget\WidgetForm;
use App\Statistics\Contract\Widget\WidgetQuery;
use App\Statistics\Contract\Widget\WidgetResultInterface;
use Cois\Plugin\EdVisit\Application\Catalog\MtsCatalog;
use Cois\Plugin\EdVisit\Application\Contract\VisitDistributionReaderInterface;
use Cois\Plugin\EdVisit\Application\Contract\VisitDurationReaderInterface;
use Cois\Plugin\EdVisit\Domain\Enum\ArrivalMode;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCategory;
use Cois\Plugin\EdVisit\EdVisitBundle;
use Symfony\Component\Translation\StaticMessage;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The cards of the ED visit on the statistics overview (ADR 059, #2844). The rules of each card are in
 * `docs/statistics-and-pages.md`.
 *
 * @psalm-api Collected through the tag of the interface.
 */
final readonly class EdVisitWidgets implements StatisticsWidgetProviderInterface
{
    public const string MEAN_TIME_TO_PHYSICIAN = 'ed_visit.mean_time_to_physician';

    public const string MTS_CATEGORIES = 'ed_visit.mts_categories';

    public const string ARRIVAL_MODES = 'ed_visit.arrival_modes';

    public const string TOP_MTS_INDICATORS = 'ed_visit.top_mts_indicators';

    public const string PHYSICIAN_TO_DISCHARGE = 'ed_visit.physician_to_discharge';

    private const int TOP_INDICATORS = 10;

    private const string DOMAIN = 'EdVisit';

    public function __construct(
        private VisitDistributionReaderInterface $visits,
        private VisitDurationReaderInterface $durations,
        private MtsCatalog $catalog,
    ) {
    }

    #[\Override]
    public static function pluginKey(): string
    {
        return EdVisitBundle::pluginKey();
    }

    #[\Override]
    public static function widgets(): array
    {
        $notDocumented = new FactBucket(VisitDistributionReaderInterface::NOT_DOCUMENTED, new TranslatableMessage('stats.encounter.not_documented', domain: 'EdVisit'));
        $mtsCategories = [...self::buckets(array_column(MtsCategory::cases(), 'value'), 'encounter.mts.category.%s.name'), $notDocumented];
        $minutes = new TranslatableMessage('ed_visit.widget.minutes', domain: 'EdVisit');

        return [
            new StatisticsWidget(
                key: self::MEAN_TIME_TO_PHYSICIAN,
                label: new TranslatableMessage('ed_visit.widget.mean_time_to_physician', domain: 'EdVisit'),
                form: WidgetForm::Figure,
                policy: StatisticsPolicy::OwnHospitals,
                unit: $minutes,
            ),
            new StatisticsWidget(
                key: self::MTS_CATEGORIES,
                label: new TranslatableMessage('stats.encounter.mts.categories', domain: 'EdVisit'),
                form: WidgetForm::Distribution,
                policy: StatisticsPolicy::OwnHospitals,
                buckets: $mtsCategories,
                template: '@EdVisit/widget/mts_categories.html.twig',
            ),
            new StatisticsWidget(
                key: self::ARRIVAL_MODES,
                label: new TranslatableMessage('data_catalog.variable.ed_visit.arrival_mode.label', domain: 'EdVisit'),
                form: WidgetForm::Distribution,
                policy: StatisticsPolicy::OwnHospitals,
                buckets: [...self::buckets(array_column(ArrivalMode::cases(), 'value'), 'ed_visit.widget.arrival_mode.%s'), $notDocumented],
                template: '@EdVisit/widget/arrival_modes.html.twig',
            ),
            new StatisticsWidget(
                key: self::TOP_MTS_INDICATORS,
                label: new TranslatableMessage('ed_visit.widget.top_mts_indicators', ['top' => self::TOP_INDICATORS], domain: self::DOMAIN),
                form: WidgetForm::Ranking,
                policy: StatisticsPolicy::OwnHospitals,
                buckets: [$notDocumented],
                template: '@EdVisit/widget/top_mts_indicators.html.twig',
                limit: self::TOP_INDICATORS,
            ),
            new StatisticsWidget(
                key: self::PHYSICIAN_TO_DISCHARGE,
                label: new TranslatableMessage('ed_visit.widget.physician_to_discharge', domain: 'EdVisit'),
                form: WidgetForm::GroupedStatistic,
                policy: StatisticsPolicy::OwnHospitals,
                buckets: $mtsCategories,
                unit: $minutes,
                template: '@EdVisit/widget/physician_to_discharge.html.twig',
            ),
        ];
    }

    #[\Override]
    public function result(string $widgetKey, WidgetQuery $query): ?WidgetResultInterface
    {
        $hospitalIds = $query->hospitalIds ?? throw new \LogicException('The widgets of the ED visit need the hospitals of the scope.');

        return match ($widgetKey) {
            self::MEAN_TIME_TO_PHYSICIAN => self::mean($this->durations->admissionToPhysician($hospitalIds, $query->from, $query->toExclusive)),
            self::MTS_CATEGORIES => self::distribution($this->visits->byMtsCategory($hospitalIds, $query->from, $query->toExclusive)),
            self::ARRIVAL_MODES => self::distribution($this->visits->byArrivalMode($hospitalIds, $query->from, $query->toExclusive)),
            self::TOP_MTS_INDICATORS => $this->indicators($this->visits->byMtsIndicator($hospitalIds, $query->from, $query->toExclusive)),
            self::PHYSICIAN_TO_DISCHARGE => self::boxes($this->durations->physicianToDischargeByMtsCategory($hospitalIds, $query->from, $query->toExclusive)),
            default => null,
        };
    }

    /**
     * @param array<int, array{visits: int, minutes: int}> $durations hospital id => valid durations and their sum
     */
    private static function mean(array $durations): ?FigureResult
    {
        if ([] === $durations) {
            return null;
        }

        $visits = array_column($durations, 'visits');

        return new FigureResult(
            array_sum(array_column($durations, 'minutes')) / array_sum($visits),
            array_combine(array_keys($durations), $visits),
        );
    }

    /**
     * @param array<string, array{p10: float, q1: float, median: float, q3: float, p90: float, visits: array<int, int>}> $durations
     */
    private static function boxes(array $durations): ?GroupedStatisticResult
    {
        return [] === $durations ? null : new GroupedStatisticResult(array_map(
            static fn (array $category): StatisticResult => new StatisticResult(
                $category['median'],
                $category['q1'],
                $category['q3'],
                $category['visits'],
                [10 => $category['p10'], 90 => $category['p90']],
            ),
            $durations,
        ));
    }

    /**
     * @param array<int, array<array-key, int>> $visits hospital id => code of the indicator => visits
     */
    private function indicators(array $visits): ?RankingResult
    {
        $distribution = self::distribution($visits);
        if (!$distribution instanceof DistributionResult) {
            return null;
        }

        $labels = [];
        foreach (array_keys(array_diff_key($distribution->buckets, [VisitDistributionReaderInterface::NOT_DOCUMENTED => true])) as $code) {
            // PHP turns a numeric code into an integer key.
            $labels[$code] = $this->catalog->indicator((string) $code) ?? new StaticMessage((string) $code);
        }

        return new RankingResult($distribution->buckets, $labels, $distribution->casesByHospital);
    }

    /**
     * @param array<int, array<array-key, int>> $visits hospital id => value => visits
     */
    private static function distribution(array $visits): ?DistributionResult
    {
        if ([] === $visits) {
            return null;
        }

        $buckets = [];
        $casesByHospital = [];
        foreach ($visits as $hospitalId => $values) {
            foreach ($values as $value => $count) {
                $buckets[$value]['cases'] = ($buckets[$value]['cases'] ?? 0) + $count;
                $buckets[$value]['hospitalIds'][] = $hospitalId;
                $casesByHospital[$hospitalId] = ($casesByHospital[$hospitalId] ?? 0) + $count;
            }
        }

        return new DistributionResult($buckets, $casesByHospital);
    }

    /**
     * @param list<string> $keys
     *
     * @return list<FactBucket>
     */
    private static function buckets(array $keys, string $label): array
    {
        return array_map(
            static fn (string $key): FactBucket => new FactBucket($key, new TranslatableMessage(\sprintf($label, $key), domain: self::DOMAIN)),
            $keys,
        );
    }
}
