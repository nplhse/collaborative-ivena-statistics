<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Statistics;

use App\Statistics\Contract\FactSource\EncounterFactSource;
use App\Statistics\Contract\FactSource\EncounterFactSourceProviderInterface;
use App\Statistics\Contract\FactSource\FactBucket;
use App\Statistics\Contract\FactSource\FactDimension;
use Cois\Plugin\EdVisit\Domain\Enum\CareLevel;
use Cois\Plugin\EdVisit\Domain\Enum\CaseStatus;
use Cois\Plugin\EdVisit\Domain\Enum\Disposition;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCategory;
use Cois\Plugin\EdVisit\EdVisitBundle;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The dimensions of the ED visit in the Analysis Explorer, the view `ed_visit_facts` (ADR 059, #2845). An encounter has
 * at most one ED visit. The rules of each dimension are in `docs/statistics-and-pages.md`.
 *
 * @psalm-api Collected through the tag of the interface.
 */
final readonly class EdVisitFactSources implements EncounterFactSourceProviderInterface
{
    /**
     * The diagrams of the shipped catalog (`mts-de.json`) by code. The buckets of a fact source are fixed when the
     * container is built, so a diagram added in the back office counts as missing until a release lists it here.
     */
    public const array MTS_DIAGRAMS = [
        'abdominelle_schmerzen_bei_erwachsenen',
        'abdominelle_schmerzen_bei_kindern',
        'abszesse_und_lokale_infektionen',
        'allergie',
        'angriff_zustand_nach',
        'atemproblem_bei_erwachsenen',
        'auffaelliges_verhalten',
        'betrunkener_eindruck',
        'bisse_und_stiche',
        'chemikalienkontakt',
        'diabetes',
        'durchfaelle_und_erbrechen',
        'extremitaetenprobleme',
        'fremdkoerper',
        'gastrointestinale_blutung',
        'generelle_indikatoren',
        'gesichtsprobleme',
        'halsschmerz',
        'hautausschlaege',
        'herzklopfen',
        'hodenschmerz',
        'kollaps',
        'kopfschmerz',
        'kopfverletzung',
        'krampfanfall',
        'nackenschmerz',
        'ohrenprobleme',
        'psychische_erkrankung',
        'rueckenschmerz',
        'schweres_trauma',
        'selbstverletzung',
        'sexualinfektion',
        'stuerze',
        'thoraxschmerz',
        'ueberdosierung_und_vergiftung',
        'unwohlsein_bei_erwachsenen',
        'unwohlsein_bei_kindern',
        'urologisches_problem',
        'verbrennungen_und_verbruehungen',
        'wunden',
    ];

    private const array TIME_TO_PHYSICIAN_CLASSES = ['up_to_10', '11_to_30', '31_to_60', '61_to_120', '121_to_240', 'over_240'];

    private const string DOMAIN = 'EdVisit';

    #[\Override]
    public static function factSources(): array
    {
        return [
            new EncounterFactSource(
                pluginKey: EdVisitBundle::pluginKey(),
                key: 'ed_visit.visit',
                table: 'ed_visit_facts',
                label: new TranslatableMessage('ed_visit.plugin.name', domain: 'EdVisit'),
                dimensions: [
                    new FactDimension(
                        key: 'ed_visit.mts_category',
                        column: 'mts_category',
                        label: new TranslatableMessage('data_catalog.variable.ed_visit.mts_category.label', domain: 'EdVisit'),
                        buckets: self::buckets(array_column(MtsCategory::cases(), 'value'), 'encounter.mts.category.%s.colour'),
                        glossaryRoute: 'app_help_glossary_mts',
                        glossarySection: 'categories',
                    ),
                    new FactDimension(
                        key: 'ed_visit.mts_diagram',
                        column: 'mts_diagram',
                        label: new TranslatableMessage('data_catalog.variable.ed_visit.mts_diagram.label', domain: 'EdVisit'),
                        buckets: self::buckets(self::MTS_DIAGRAMS, 'ed_visit.statistics.mts_diagram.%s'),
                        glossaryRoute: 'app_help_glossary_mts',
                        glossarySection: 'diagrams',
                    ),
                    new FactDimension(
                        key: 'ed_visit.case_status',
                        column: 'case_status',
                        label: new TranslatableMessage('data_catalog.variable.ed_visit.case_status.label', domain: 'EdVisit'),
                        buckets: self::buckets(array_column(CaseStatus::cases(), 'value'), 'encounter.visit.case_status.%s'),
                    ),
                    new FactDimension(
                        key: 'ed_visit.disposition',
                        column: 'disposition',
                        label: new TranslatableMessage('data_catalog.variable.ed_visit.disposition.label', domain: 'EdVisit'),
                        buckets: self::buckets(array_column(Disposition::cases(), 'value'), 'encounter.disposition.%s'),
                    ),
                    new FactDimension(
                        key: 'ed_visit.care_level',
                        column: 'care_level',
                        label: new TranslatableMessage('encounter.course.field.care_level', domain: 'EdVisit'),
                        buckets: self::buckets(array_column(CareLevel::cases(), 'value'), 'encounter.care_level.%s'),
                    ),
                    new FactDimension(
                        key: 'ed_visit.time_to_physician_class',
                        column: 'time_to_physician_class',
                        label: new TranslatableMessage('ed_visit.statistics.time_to_physician_class', domain: 'EdVisit'),
                        buckets: self::buckets(self::TIME_TO_PHYSICIAN_CLASSES, 'ed_visit.statistics.time_to_physician_class.%s'),
                    ),
                    new FactDimension(
                        key: 'ed_visit.physician_within_target',
                        column: 'physician_within_target',
                        label: new TranslatableMessage('ed_visit.statistics.physician_within_target', domain: 'EdVisit'),
                        buckets: self::buckets(['yes', 'no'], 'ed_visit.statistics.physician_within_target.%s'),
                    ),
                ],
                pluginRecord: true,
            ),
        ];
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
