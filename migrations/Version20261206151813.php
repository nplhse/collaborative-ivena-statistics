<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Saved user views keep the description that was generated when they were saved (#2155). Up to #2147 the generated
 * text put the whole title into the sentence ("Allocation counts grouped by Allocations by Gender."), and until #2153
 * and #2154 it used the heading label and spoke of allocations for hospital views. Such a stored text no longer equals
 * the generated one, so the explorer treated it as written by hand and kept it.
 *
 * Only descriptions that are exactly one of those generated texts with a known dimension label are rewritten to the
 * current text (EN or DE, the language they were saved in). Hand-written descriptions and system views (which store
 * translation keys) stay as they are. The labels are frozen here, as they were when the texts were generated.
 */
final class Version20261206151813 extends AbstractMigration
{
    /** English heading label => in-sentence label (#2154). */
    private const array EN_LABELS = [
        'Gender' => 'gender',
        'Urgency' => 'urgency',
        'Age group' => 'age group',
        'Department' => 'department',
        'Hospital cohort (allocation)' => 'hospital cohort (allocation)',
        'Speciality' => 'speciality',
        'Occasion' => 'occasion',
        'Assignment type' => 'assignment type',
        'Indication' => 'indication',
        'Secondary indication' => 'secondary indication',
        'Infection' => 'infection',
        'Weekday' => 'weekday',
        'Hour' => 'hour',
        'Transport type' => 'transport type',
        'Transport time (intervals)' => 'transport time (intervals)',
        'Day-time bucket' => 'day-time bucket',
        'Shift bucket' => 'shift bucket',
        'Resuscitation room required' => 'resuscitation room required',
        'Cath lab required' => 'cath lab required',
        'CPR performed' => 'CPR performed',
        'Ventilation' => 'ventilation',
        'Shock' => 'shock',
        'Work accident' => 'work accident',
        'Pregnancy' => 'pregnancy',
        'Physician escort' => 'physician escort',
        'Clinical resources' => 'clinical resources',
        'Clinical features' => 'clinical features',
        'Hospital' => 'hospital',
        'State' => 'state',
        'Dispatch area' => 'dispatch area',
        'Care tier' => 'care tier',
        'Size' => 'size',
        'Location' => 'location',
        'Hospital cohort' => 'hospital cohort',
        'Participation group' => 'participation group',
    ];

    /** German heading labels; the in-sentence label is the same (#2154). */
    private const array DE_LABELS = [
        'Geschlecht', 'Dringlichkeit', 'Altersgruppe', 'Abteilung', 'Krankenhauskohorte', 'Fachrichtung', 'Anlass',
        'Zuweisungstyp', 'Indikation', 'Sekundärindikation', 'Infektion', 'Wochentag', 'Stunde', 'Transportart',
        'Transportzeit-Bucket', 'Tageszeit', 'Schicht', 'Schockraum angefordert', 'Herzkatheter angefordert',
        'Reanimation', 'Beatmung', 'Schock', 'Arbeitsunfall', 'Schwangerschaft', 'Arztbegleitung',
        'Klinische Ressourcen', 'Klinische Merkmale', 'Krankenhaus', 'Bundesland', 'Leitstelle', 'Versorgungsstufe',
        'Größe', 'Standort', 'Teilnahmegruppe',
    ];

    private const string USER_VIEW = 'v.is_system = FALSE AND v.description IS NOT NULL';

    private const string HOSPITALS = "(v.config_json::jsonb ->> 'dataSource') = 'hospitals'";

    public function getDescription(): string
    {
        return 'Rewrite stored generated descriptions of saved explorer user views to the current generated text.';
    }

    public function up(Schema $schema): void
    {
        $en = $this->labels(array_map(null, array_keys(self::EN_LABELS), array_values(self::EN_LABELS)));
        $de = $this->labels(array_map(static fn (string $label): array => [$label, $label], self::DE_LABELS));

        // Up to #2147, English: the title "Allocations by X" / "Hospitals by X" as the dimension.
        $this->rewrite($en, "v.description = 'Allocation counts grouped by Allocations by ' || m.heading || '.'", "'Allocation counts grouped by ' || m.inline || '.'");
        $this->rewrite($en, "v.description = 'Allocation counts grouped by Hospitals by ' || m.heading || '.'", "'Hospitals grouped by ' || m.inline || '.'");
        $this->rewrite($en, "v.description LIKE '% allocation counts by Allocations by ' || m.heading || ', shown as %.'", "replace(v.description, ' allocation counts by Allocations by ' || m.heading || ', ', ' allocation counts by ' || m.inline || ', ')");
        $this->rewrite($en, "v.description LIKE 'Allocation counts by Allocations by ' || m.heading || ', grouped by %.'", "replace(v.description, 'Allocation counts by Allocations by ' || m.heading || ', ', 'Allocation counts by ' || m.inline || ', ')");

        // From #2147 to #2153/#2154, English: the heading label, and allocation counts for hospital views too.
        $this->rewrite($en, "v.description = 'Allocation counts grouped by ' || m.heading || '.' AND ".self::HOSPITALS, "'Hospitals grouped by ' || m.inline || '.'");
        $this->rewrite($en, "v.description = 'Allocation counts grouped by ' || m.heading || '.' AND m.heading <> m.inline", "'Allocation counts grouped by ' || m.inline || '.'");
        $this->rewrite($en, "v.description LIKE '% allocation counts by ' || m.heading || ', shown as %.' AND m.heading <> m.inline", "replace(v.description, ' allocation counts by ' || m.heading || ', ', ' allocation counts by ' || m.inline || ', ')");
        $this->rewrite($en, "v.description LIKE 'Allocation counts by ' || m.heading || ', grouped by %.' AND m.heading <> m.inline", "replace(v.description, 'Allocation counts by ' || m.heading || ', ', 'Allocation counts by ' || m.inline || ', ')");

        // Up to #2147, German: the title "Zuweisungen nach X" / "Krankenhäuser nach X" as the dimension.
        $this->rewrite($de, "v.description = 'Zuweisungszahlen gruppiert nach Zuweisungen nach ' || m.heading || '.'", "'Zuweisungszahlen gruppiert nach ' || m.inline || '.'");
        $this->rewrite($de, "v.description = 'Zuweisungszahlen gruppiert nach Krankenhäuser nach ' || m.heading || '.'", "'Krankenhäuser gruppiert nach ' || m.inline || '.'");
        $this->rewrite($de, "v.description LIKE '% Zuweisungszahlen nach Zuweisungen nach ' || m.heading || ', dargestellt als %.'", "replace(v.description, ' Zuweisungszahlen nach Zuweisungen nach ' || m.heading || ', ', ' Zuweisungszahlen nach ' || m.inline || ', ')");
        $this->rewrite($de, "v.description LIKE 'Zuweisungszahlen nach Zuweisungen nach ' || m.heading || ', gruppiert nach %.'", "replace(v.description, 'Zuweisungszahlen nach Zuweisungen nach ' || m.heading || ', ', 'Zuweisungszahlen nach ' || m.inline || ', ')");

        // From #2147 to #2153, German: allocation counts for hospital views (allocation texts are already current).
        $this->rewrite($de, "v.description = 'Zuweisungszahlen gruppiert nach ' || m.heading || '.' AND ".self::HOSPITALS, "'Krankenhäuser gruppiert nach ' || m.inline || '.'");
    }

    public function down(Schema $schema): void
    {
        // Deliberately empty: the old texts were wrong, and a rewritten description is still a valid description.
    }

    private function rewrite(string $labels, string $condition, string $newDescription): void
    {
        $this->addSql(sprintf(
            'UPDATE saved_explorer_view v SET description = %s FROM (VALUES %s) AS m(heading, inline) WHERE %s AND %s',
            $newDescription,
            $labels,
            self::USER_VIEW,
            $condition,
        ));
    }

    /**
     * @param list<array{string, string}> $pairs
     */
    private function labels(array $pairs): string
    {
        return implode(', ', array_map(
            fn (array $pair): string => sprintf('(%s, %s)', $this->connection->quote($pair[0]), $this->connection->quote($pair[1])),
            $pairs,
        ));
    }
}
