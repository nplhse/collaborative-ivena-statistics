<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Statistics;

use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\StatisticsPolicy;
use App\Statistics\Contract\Widget\DistributionResult;
use App\Statistics\Contract\Widget\FigureResult;
use App\Statistics\Contract\Widget\GroupedStatisticResult;
use App\Statistics\Contract\Widget\StatisticResult;
use App\Statistics\Contract\Widget\StatisticsWidget;
use App\Statistics\Contract\Widget\StatisticsWidgetProviderInterface;
use App\Statistics\Contract\Widget\WidgetForm;
use App\Statistics\Contract\Widget\WidgetQuery;
use App\Statistics\Contract\Widget\WidgetResultInterface;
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

    public const string UNLISTED_INDICATOR = 'unlisted';

    /**
     * The indicators of the shipped catalog (`mts-de.json`): code and German name. The buckets of a widget are fixed when
     * the container is built, so an indicator added in the back office counts as unlisted until a release names it here.
     */
    public const array MTS_INDICATORS = [
        'akutes_neurologisches_defizit_juenger_als_24h' => 'Akutes neurologisches Defizit jünger als 24h',
        'alter_25_jahre_oder_juenger' => 'Alter 25 Jahre oder jünger',
        'androhung_von_gewalt_oder_hohes_risiko_der_fremdgefaehrdung' => 'Androhung von Gewalt oder hohes Risiko der Fremdgefährdung',
        'anhaltendes_erbrechen' => 'Anhaltendes Erbrechen',
        'anhaltendes_herzklopfen' => 'Anhaltendes Herzklopfen',
        'anzeichen_fuer_dehydration' => 'Anzeichen für Dehydration',
        'auffaellige_haematologische_oder_metabolische_anamnese' => 'Auffällige hämatologische oder metabolische Anamnese',
        'auffaellige_kardiale_anamnese' => 'Auffällige kardiale Anamnese',
        'auffaellige_psychiatrische_anamnese' => 'Auffällige psychiatrische Anamnese',
        'auffaellige_respiratorische_anamnese' => 'Auffällige respiratorische Anamnese',
        'auffaelliger_verletzungsmechanismus' => 'Auffälliger Verletzungsmechanismus',
        'bericht_ueber_bewusstlosigkeit' => 'Bericht über Bewusstlosigkeit',
        'bericht_ueber_kopfverletzung' => 'Bericht über Kopfverletzung',
        'blutungsneigung' => 'Blutungsneigung',
        'direktes_rueckentrauma' => 'Direktes Rückentrauma',
        'dysurie' => 'Dysurie',
        'eigengefaehrdung_ohne_andere_psychische_erkrankung' => 'Eigengefährdung ohne andere psychische Erkrankung',
        'erbrechen' => 'Erbrechen',
        'erbrechen_von_blut' => 'Erbrechen von Blut',
        'erschoepfungszustand' => 'Erschöpfungszustand',
        'fehlstellung' => 'Fehlstellung',
        'frisch_oder_altblutiger_stuhlgang' => 'Frisch- oder altblutiger Stuhlgang',
        'frisches_neurologisches_defizit_aelter_als_24h' => 'Frisches neurologisches Defizit älter als 24h',
        'gefaehrdete_distale_durchblutung' => 'Gefährdete (distale) Durchblutung',
        'gefaehrdeter_atemweg' => 'Gefährdeter Atemweg',
        'grobe_fehlstellung' => 'Grobe Fehlstellung',
        'grossflaechiger_hautausschlag_oder_blaeschenbildung' => 'Großflächiger Hautausschlag oder Bläschenbildung',
        'harnverhalt' => 'Harnverhalt',
        'heiss' => 'Heiß',
        'hyperglykaemie_mit_ketose' => 'Hyperglykämie mit Ketose',
        'hypoglykaemie' => 'Hypoglykämie',
        'juenger_reduzierte_sehschaerfe' => 'Jünger reduzierte Sehschärfe',
        'juengerer_leichter_juckreiz' => 'Jüngerer leichter Juckreiz',
        'juengerer_leichter_schmerz' => 'Jüngerer leichter Schmerz',
        'juengeres_problem' => 'Jüngeres Problem',
        'kann_nicht_in_ganzen_saetzen_sprechen' => 'Kann nicht in ganzen Sätzen sprechen',
        'kardialer_schmerz' => 'Kardialer Schmerz',
        'keuchen' => 'Keuchen',
        'kolikartige_schmerzen' => 'Kolikartige Schmerzen',
        'kopfhauthaematom' => 'Kopfhauthämatom',
        'lokale_infektion' => 'Lokale Infektion',
        'makrohaematurie' => 'Makrohämaturie',
        'meningismuszeichen' => 'Meningismuszeichen',
        'maessiger_schmerz' => 'Mäßiger Schmerz',
        'maessiges_risiko_der_eigengefaehrdung' => 'Mäßiges Risiko der Eigengefährdung',
        'neuer_unnormaler_puls' => 'Neuer unnormaler Puls',
        'neuer_verwirrtheitszustand' => 'Neuer Verwirrtheitszustand',
        'nicht_verblassender_ausschlag' => 'Nicht verblassender Ausschlag',
        'niedrige_o2_saettigung' => 'Niedrige O2-Sättigung',
        'pleuraschmerz' => 'Pleuraschmerz',
        'produktiver_husten' => 'Produktiver Husten',
        'rasches_einsetzen' => 'Rasches Einsetzen',
        'schmerzen_in_der_schulterspitze' => 'Schmerzen in der Schulterspitze',
        'schock' => 'Schock',
        'schwellung' => 'Schwellung',
        'sehr_heiss' => 'Sehr heiß',
        'sehr_niedrige_o2_saettigung' => 'Sehr niedrige O2-Sättigung',
        'sepsisverdacht' => 'Sepsisverdacht',
        'skrotumschwellung_roetung' => 'Skrotumschwellung/-rötung',
        'stridor' => 'Stridor',
        'staerkster_schmerz' => 'Stärkster Schmerz',
        'teerstuhl_oder_frische_blutauflagerung' => 'Teerstuhl oder frische Blutauflagerung',
        'unpassende_vorgeschichte' => 'Unpassende Vorgeschichte',
        'unstillbare_grosse_blutung' => 'Unstillbare große Blutung',
        'unstillbare_kleine_blutung' => 'Unstillbare kleine Blutung',
        'unterkuehlt' => 'Unterkühlt',
        'unzureichende_atmung' => 'Unzureichende Atmung',
        'veraenderter_bewusstseinszustand' => 'Veränderter Bewusstseinszustand',
        'veraenderter_bewusstseinszustand_vollstaendig_durch_alkoholgenus' => 'Veränderter Bewusstseinszustand vollständig durch Alkoholgenuss erklärbar',
        'ueberwaermt' => 'Überwärmt',
    ];

    private const int TOP_INDICATORS = 10;

    private const string DOMAIN = 'EdVisit';

    public function __construct(
        private VisitDistributionReaderInterface $visits,
        private VisitDurationReaderInterface $durations,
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
                form: WidgetForm::Distribution,
                policy: StatisticsPolicy::OwnHospitals,
                buckets: [
                    // German in every language, as in the glossary: most indicators have no established English name.
                    ...array_map(static fn (string $code, string $name): FactBucket => new FactBucket($code, new StaticMessage($name)), array_keys(self::MTS_INDICATORS), self::MTS_INDICATORS),
                    new FactBucket(self::UNLISTED_INDICATOR, new TranslatableMessage('ed_visit.widget.unlisted_indicator', domain: 'EdVisit')),
                    $notDocumented,
                ],
                template: '@EdVisit/widget/top_mts_indicators.html.twig',
                limit: self::TOP_INDICATORS,
                unranked: [self::UNLISTED_INDICATOR, VisitDistributionReaderInterface::NOT_DOCUMENTED],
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
            self::TOP_MTS_INDICATORS => self::distribution(array_map(
                self::groupUnlistedIndicators(...),
                $this->visits->byMtsIndicator($hospitalIds, $query->from, $query->toExclusive),
            )),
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
     * @param array<int, array<string, int>> $visits hospital id => value => visits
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
     * @param array<string, int> $visits indicator code => visits
     *
     * @return array<string, int>
     */
    private static function groupUnlistedIndicators(array $visits): array
    {
        $listed = array_intersect_key($visits, [...self::MTS_INDICATORS, VisitDistributionReaderInterface::NOT_DOCUMENTED => true]);
        $unlisted = array_sum(array_diff_key($visits, $listed));

        return 0 === $unlisted ? $listed : [...$listed, self::UNLISTED_INDICATOR => $unlisted];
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
