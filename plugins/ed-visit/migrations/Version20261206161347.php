<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The tables of the plugin that migrations of the application created before the plugin was split off, with their
 * reference data (#2758, ADR 061). The migration creates them when all of them are missing and changes nothing when
 * they exist, so the same plugin works with an application that still creates them and with one that does not (#2755).
 *
 * The state is the one after Version20261127112902 of the application, on which the other migrations of the plugin
 * build. The timestamp is therefore just before the first of them, Version20261206161348.
 *
 * Reference data: the MTS catalog (ADR 032) and the curated plausibility seed as a draft snapshot (ADR 033). The values
 * are carried here so that a later change to the code cannot change them.
 */
final class Version20261206161347 extends AbstractMigration
{
    private const array TABLES = [
        'ed_visit',
        'encounter_match',
        'encounter_mts_alias',
        'encounter_mts_diagram',
        'encounter_mts_diagram_indicator',
        'encounter_mts_indicator',
        'encounter_plausibility_area',
        'encounter_plausibility_area_code',
        'encounter_plausibility_area_diagram',
        'encounter_plausibility_cell',
        'encounter_plausibility_snapshot',
        'encounter_plausibility_snapshot_code',
        'encounter_suspected_duplicate',
        'encounter_validation_item',
        'encounter_validation_sample',
    ];

    /** code => [German name, English name] */
    private const array DIAGRAMS = [
        'abdominelle_schmerzen_bei_erwachsenen' => ['Abdominelle Schmerzen bei Erwachsenen', 'Abdominal pain in adults'],
        'abdominelle_schmerzen_bei_kindern' => ['Abdominelle Schmerzen bei Kindern', 'Abdominal pain in children'],
        'abszesse_und_lokale_infektionen' => ['Abszesse und lokale Infektionen', 'Abscesses and local infections'],
        'allergie' => ['Allergie', 'Allergy'],
        'angriff_zustand_nach' => ['Angriff (Zustand nach)', 'Assault'],
        'atemproblem_bei_erwachsenen' => ['Atemproblem bei Erwachsenen', 'Shortness of breath in adults'],
        'auffaelliges_verhalten' => ['Auffälliges Verhalten', 'Behaving strangely'],
        'betrunkener_eindruck' => ['Betrunkener Eindruck', 'Apparently drunk'],
        'bisse_und_stiche' => ['Bisse und Stiche', 'Bites and stings'],
        'chemikalienkontakt' => ['Chemikalienkontakt', 'Exposure to chemicals'],
        'diabetes' => ['Diabetes', 'Diabetes'],
        'durchfaelle_und_erbrechen' => ['Durchfälle und Erbrechen', 'Diarrhoea and vomiting'],
        'extremitaetenprobleme' => ['Extremitätenprobleme', 'Limb problems'],
        'fremdkoerper' => ['Fremdkörper', 'Foreign body'],
        'gastrointestinale_blutung' => ['Gastrointestinale Blutung', 'GI bleeding'],
        'generelle_indikatoren' => ['Generelle Indikatoren', null],
        'gesichtsprobleme' => ['Gesichtsprobleme', 'Facial problems'],
        'halsschmerz' => ['Halsschmerz', 'Sore throat'],
        'hautausschlaege' => ['Hautausschläge', 'Rashes'],
        'herzklopfen' => ['Herzklopfen', 'Palpitations'],
        'hodenschmerz' => ['Hodenschmerz', 'Testicular pain'],
        'kollaps' => ['Kollaps', 'Collapsed adult'],
        'kopfschmerz' => ['Kopfschmerz', 'Headache'],
        'kopfverletzung' => ['Kopfverletzung', 'Head injury'],
        'krampfanfall' => ['Krampfanfall', 'Fits'],
        'nackenschmerz' => ['Nackenschmerz', 'Neck pain'],
        'ohrenprobleme' => ['Ohrenprobleme', 'Ear problems'],
        'psychische_erkrankung' => ['Psychische Erkrankung', 'Mental illness'],
        'rueckenschmerz' => ['Rückenschmerz', 'Back pain'],
        'schweres_trauma' => ['Schweres Trauma', 'Major trauma'],
        'selbstverletzung' => ['Selbstverletzung', 'Self-harm'],
        'sexualinfektion' => ['Sexualinfektion', 'Sexually acquired infection'],
        'stuerze' => ['Stürze', 'Falls'],
        'thoraxschmerz' => ['Thoraxschmerz', 'Chest pain'],
        'ueberdosierung_und_vergiftung' => ['Überdosierung und Vergiftung', 'Overdose and poisoning'],
        'unwohlsein_bei_erwachsenen' => ['Unwohlsein bei Erwachsenen', 'Unwell adult'],
        'unwohlsein_bei_kindern' => ['Unwohlsein bei Kindern', 'Unwell child'],
        'urologisches_problem' => ['Urologisches Problem', 'Urinary problems'],
        'verbrennungen_und_verbruehungen' => ['Verbrennungen und Verbrühungen', 'Burns and scalds'],
        'wunden' => ['Wunden', 'Wounds'],
    ];

    /** code => [German name, English name] */
    private const array INDICATORS = [
        'akutes_neurologisches_defizit_juenger_als_24h' => ['Akutes neurologisches Defizit jünger als 24h', null],
        'alter_25_jahre_oder_juenger' => ['Alter 25 Jahre oder jünger', null],
        'androhung_von_gewalt_oder_hohes_risiko_der_fremdgefaehrdung' => ['Androhung von Gewalt oder hohes Risiko der Fremdgefährdung', null],
        'anhaltendes_erbrechen' => ['Anhaltendes Erbrechen', null],
        'anhaltendes_herzklopfen' => ['Anhaltendes Herzklopfen', null],
        'anzeichen_fuer_dehydration' => ['Anzeichen für Dehydration', null],
        'auffaellige_haematologische_oder_metabolische_anamnese' => ['Auffällige hämatologische oder metabolische Anamnese', null],
        'auffaellige_kardiale_anamnese' => ['Auffällige kardiale Anamnese', null],
        'auffaellige_psychiatrische_anamnese' => ['Auffällige psychiatrische Anamnese', null],
        'auffaellige_respiratorische_anamnese' => ['Auffällige respiratorische Anamnese', null],
        'auffaelliger_verletzungsmechanismus' => ['Auffälliger Verletzungsmechanismus', null],
        'bericht_ueber_bewusstlosigkeit' => ['Bericht über Bewusstlosigkeit', null],
        'bericht_ueber_kopfverletzung' => ['Bericht über Kopfverletzung', null],
        'blutungsneigung' => ['Blutungsneigung', null],
        'direktes_rueckentrauma' => ['Direktes Rückentrauma', null],
        'dysurie' => ['Dysurie', null],
        'eigengefaehrdung_ohne_andere_psychische_erkrankung' => ['Eigengefährdung ohne andere psychische Erkrankung', null],
        'erbrechen' => ['Erbrechen', null],
        'erbrechen_von_blut' => ['Erbrechen von Blut', null],
        'erschoepfungszustand' => ['Erschöpfungszustand', null],
        'fehlstellung' => ['Fehlstellung', null],
        'frisch_oder_altblutiger_stuhlgang' => ['Frisch- oder altblutiger Stuhlgang', null],
        'frisches_neurologisches_defizit_aelter_als_24h' => ['Frisches neurologisches Defizit älter als 24h', null],
        'gefaehrdete_distale_durchblutung' => ['Gefährdete (distale) Durchblutung', null],
        'gefaehrdeter_atemweg' => ['Gefährdeter Atemweg', null],
        'grobe_fehlstellung' => ['Grobe Fehlstellung', null],
        'grossflaechiger_hautausschlag_oder_blaeschenbildung' => ['Großflächiger Hautausschlag oder Bläschenbildung', null],
        'harnverhalt' => ['Harnverhalt', null],
        'heiss' => ['Heiß', null],
        'hyperglykaemie_mit_ketose' => ['Hyperglykämie mit Ketose', null],
        'hypoglykaemie' => ['Hypoglykämie', null],
        'juenger_reduzierte_sehschaerfe' => ['Jünger reduzierte Sehschärfe', null],
        'juengerer_leichter_juckreiz' => ['Jüngerer leichter Juckreiz', null],
        'juengerer_leichter_schmerz' => ['Jüngerer leichter Schmerz', null],
        'juengeres_problem' => ['Jüngeres Problem', null],
        'kann_nicht_in_ganzen_saetzen_sprechen' => ['Kann nicht in ganzen Sätzen sprechen', null],
        'kardialer_schmerz' => ['Kardialer Schmerz', null],
        'keuchen' => ['Keuchen', null],
        'kolikartige_schmerzen' => ['Kolikartige Schmerzen', null],
        'kopfhauthaematom' => ['Kopfhauthämatom', null],
        'lokale_infektion' => ['Lokale Infektion', null],
        'maessiger_schmerz' => ['Mäßiger Schmerz', null],
        'maessiges_risiko_der_eigengefaehrdung' => ['Mäßiges Risiko der Eigengefährdung', null],
        'makrohaematurie' => ['Makrohämaturie', null],
        'meningismuszeichen' => ['Meningismuszeichen', null],
        'neuer_unnormaler_puls' => ['Neuer unnormaler Puls', null],
        'neuer_verwirrtheitszustand' => ['Neuer Verwirrtheitszustand', null],
        'nicht_verblassender_ausschlag' => ['Nicht verblassender Ausschlag', null],
        'niedrige_o2_saettigung' => ['Niedrige O2-Sättigung', null],
        'pleuraschmerz' => ['Pleuraschmerz', null],
        'produktiver_husten' => ['Produktiver Husten', null],
        'rasches_einsetzen' => ['Rasches Einsetzen', null],
        'schmerzen_in_der_schulterspitze' => ['Schmerzen in der Schulterspitze', null],
        'schock' => ['Schock', null],
        'schwellung' => ['Schwellung', null],
        'sehr_heiss' => ['Sehr heiß', null],
        'sehr_niedrige_o2_saettigung' => ['Sehr niedrige O2-Sättigung', null],
        'sepsisverdacht' => ['Sepsisverdacht', null],
        'skrotumschwellung_roetung' => ['Skrotumschwellung/-rötung', null],
        'staerkster_schmerz' => ['Stärkster Schmerz', null],
        'stridor' => ['Stridor', null],
        'teerstuhl_oder_frische_blutauflagerung' => ['Teerstuhl oder frische Blutauflagerung', null],
        'ueberwaermt' => ['Überwärmt', null],
        'unpassende_vorgeschichte' => ['Unpassende Vorgeschichte', null],
        'unstillbare_grosse_blutung' => ['Unstillbare große Blutung', null],
        'unstillbare_kleine_blutung' => ['Unstillbare kleine Blutung', null],
        'unterkuehlt' => ['Unterkühlt', null],
        'unzureichende_atmung' => ['Unzureichende Atmung', null],
        'veraenderter_bewusstseinszustand' => ['Veränderter Bewusstseinszustand', null],
        'veraenderter_bewusstseinszustand_vollstaendig_durch_alkoholgenus' => ['Veränderter Bewusstseinszustand vollständig durch Alkoholgenuss erklärbar', null],
    ];

    /** code => [German name, English name, PZC codes, plausible diagram codes] */
    private const array AREAS = [
        'urologie' => ['Urologie', 'Urology', [263, 711, 712, 713, 714, 715, 716, 717, 718], ['urologisches_problem', 'hodenschmerz', 'rueckenschmerz', 'abdominelle_schmerzen_bei_erwachsenen']],
        'mehrfachverletzung' => ['Mehrfachverletzung', 'Multiple injuries', [211, 212, 213, 214, 215, 219], ['extremitaetenprobleme', 'kopfverletzung', 'stuerze', 'wunden', 'schweres_trauma', 'angriff_zustand_nach']],
        'kopf_und_gesichtsverletzung' => ['Kopf- und Gesichtsverletzung', 'Head and face injury', [221, 222, 223, 224, 225], ['kopfverletzung', 'gesichtsprobleme', 'stuerze', 'wunden', 'schweres_trauma', 'angriff_zustand_nach']],
        'thoraxtrauma' => ['Thoraxtrauma', 'Chest trauma', [231, 232, 233], ['schweres_trauma']],
        'abdominaltrauma' => ['Abdominaltrauma', 'Abdominal trauma', [241, 242], ['abdominelle_schmerzen_bei_erwachsenen', 'schweres_trauma']],
        'abdomen_und_gastroenterologie' => ['Abdomen und Gastroenterologie', 'Abdomen and gastroenterology', [243, 291, 351, 353, 354], ['abdominelle_schmerzen_bei_erwachsenen', 'gastrointestinale_blutung', 'durchfaelle_und_erbrechen']],
        'rueckenschmerz' => ['Rückenschmerz', 'Back pain', [253, 254], ['rueckenschmerz', 'stuerze']],
        'wirbelsaeulenverletzung' => ['Wirbelsäulenverletzung', 'Spinal injury', [251, 252, 255], ['rueckenschmerz', 'stuerze', 'schweres_trauma']],
        'extremitaeten' => ['Extremitäten', 'Limbs', [261, 262, 271, 272, 273, 274, 275, 276, 277, 292, 324], ['extremitaetenprobleme', 'stuerze', 'wunden', 'schweres_trauma']],
        'verbrennung_und_veraetzung' => ['Verbrennung und Verätzung', 'Burns and chemical injury', [281, 282, 283], ['verbrennungen_und_verbruehungen', 'chemikalienkontakt', 'schweres_trauma']],
        'umweltbedingte_notfaelle' => ['Umweltbedingte Notfälle', 'Environmental emergencies', [284, 285, 286, 287, 288], ['kollaps', 'atemproblem_bei_erwachsenen']],
        'atemwege_und_lunge' => ['Atemwege und Lunge', 'Airway and lungs', [311, 312, 313, 314, 315, 316, 317, 318], ['atemproblem_bei_erwachsenen']],
        'anaphylaxie' => ['Anaphylaxie', 'Anaphylaxis', [321], ['allergie']],
        'synkope_und_kreislauf' => ['Synkope und Kreislauf', 'Syncope and circulation', [322, 323], ['kollaps']],
        'fieber' => ['Fieber', 'Fever', [325], ['urologisches_problem']],
        'exsikkose' => ['Exsikkose', 'Dehydration', [326], ['stuerze', 'durchfaelle_und_erbrechen']],
        'brustschmerz_und_akutes_koronarsyndrom' => ['Brustschmerz und akutes Koronarsyndrom', 'Chest pain and acute coronary syndrome', [293, 331, 332, 333], ['thoraxschmerz']],
        'herz_und_kreislauf' => ['Herz und Kreislauf', 'Heart and circulation', [341, 342, 343, 344, 345, 346, 347, 348], ['thoraxschmerz', 'herzklopfen', 'kollaps', 'atemproblem_bei_erwachsenen']],
        'rauchgas_und_kohlenmonoxid' => ['Rauchgas und Kohlenmonoxid', 'Smoke and carbon monoxide', [360, 370], ['ueberdosierung_und_vergiftung', 'atemproblem_bei_erwachsenen']],
        'psychiatrie_und_intoxikation' => ['Psychiatrie und Intoxikation', 'Psychiatry and intoxication', [361, 362, 363, 364, 365, 366, 367, 368, 431, 432, 433, 434, 435], ['betrunkener_eindruck', 'selbstverletzung', 'ueberdosierung_und_vergiftung', 'psychische_erkrankung', 'auffaelliges_verhalten', 'angriff_zustand_nach']],
        'sepsis' => ['Sepsis', 'Sepsis', [373, 374], ['urologisches_problem']],
        'infektionen' => ['Infektionen', 'Infections', [371, 372, 375, 376, 377, 378], []],
        'stoffwechsel' => ['Stoffwechsel', 'Metabolism', [391, 392, 393], ['diabetes']],
        'neurologie' => ['Neurologie', 'Neurology', [411, 412, 413, 414, 415, 421, 422, 423, 425], ['kollaps', 'krampfanfall', 'auffaelliges_verhalten', 'kopfschmerz']],
    ];

    private const int SEED_POINTS = 3;

    public function getDescription(): string
    {
        return 'Create the ED visit tables and their reference data unless the application created them (#2758)';
    }

    public function up(Schema $schema): void
    {
        $missing = array_values(array_filter(self::TABLES, fn (string $table): bool => !$this->sm->tableExists($table)));
        if ([] === $missing) {
            // Not skipIf(): a skipped migration is not recorded and would stay pending.
            $this->write('All tables exist, nothing to do.');

            return;
        }

        $this->abortIf(
            \count($missing) < \count(self::TABLES),
            \sprintf('Some tables of the ED visit plugin exist, but these are missing: %s. Restore them from a backup.', implode(', ', $missing)),
        );

        $this->createMtsCatalog();
        $this->createPlausibility();
        $this->createVisits();
        $this->createMatches();
        $this->createValidation();
        $this->seedMtsCatalog();
        $this->seedPlausibility();
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The tables may hold data from before this migration.');
    }

    private function createMtsCatalog(): void
    {
        foreach (['diagram', 'indicator'] as $kind) {
            $this->addSql(\sprintf('CREATE TABLE encounter_mts_%s (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, code VARCHAR(64) NOT NULL, german_name VARCHAR(255) NOT NULL, english_name VARCHAR(255) DEFAULT NULL, source VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, first_seen_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))', $kind));
            $this->addSql(\sprintf('CREATE UNIQUE INDEX uniq_encounter_mts_%1$s_code ON encounter_mts_%1$s (code)', $kind));
            $this->addSql(\sprintf("ALTER TABLE encounter_mts_%1\$s ADD CONSTRAINT chk_encounter_mts_%1\$s_source CHECK (source IN ('orbis_export', 'mts_edition', 'manual', 'first_seen'))", $kind));
            $this->addSql(\sprintf("ALTER TABLE encounter_mts_%1\$s ADD CONSTRAINT chk_encounter_mts_%1\$s_status CHECK (status IN ('curated', 'provisional', 'merged'))", $kind));
        }

        $this->addSql('CREATE TABLE encounter_mts_alias (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, kind VARCHAR(16) NOT NULL, code VARCHAR(64) NOT NULL, label VARCHAR(255) NOT NULL, target_code VARCHAR(64) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_encounter_mts_alias_kind_target ON encounter_mts_alias (kind, target_code)');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_mts_alias_kind_code ON encounter_mts_alias (kind, code)');
        $this->addSql("ALTER TABLE encounter_mts_alias ADD CONSTRAINT chk_encounter_mts_alias_kind CHECK (kind IN ('diagram', 'indicator'))");
        // Resolution takes one step: an alias never points to itself (MtsCatalogCuration checks the rest).
        $this->addSql('ALTER TABLE encounter_mts_alias ADD CONSTRAINT chk_encounter_mts_alias_target CHECK (code <> target_code)');

        $this->addSql('CREATE TABLE encounter_mts_diagram_indicator (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, diagram_id INT NOT NULL, indicator_id INT NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_encounter_mts_diagram_indicator_indicator ON encounter_mts_diagram_indicator (indicator_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_mts_diagram_indicator ON encounter_mts_diagram_indicator (diagram_id, indicator_id)');
        $this->addSql('CREATE INDEX IDX_61B50F4D2BE2E806 ON encounter_mts_diagram_indicator (diagram_id)');
        $this->addSql('ALTER TABLE encounter_mts_diagram_indicator ADD CONSTRAINT FK_61B50F4D2BE2E806 FOREIGN KEY (diagram_id) REFERENCES encounter_mts_diagram (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE encounter_mts_diagram_indicator ADD CONSTRAINT FK_61B50F4D4402854A FOREIGN KEY (indicator_id) REFERENCES encounter_mts_indicator (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    private function createPlausibility(): void
    {
        $this->addSql('CREATE TABLE encounter_plausibility_area (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, code VARCHAR(64) NOT NULL, german_name VARCHAR(255) NOT NULL, english_name VARCHAR(255) DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_plausibility_area_code ON encounter_plausibility_area (code)');

        $this->addSql('CREATE TABLE encounter_plausibility_area_code (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, pzc SMALLINT NOT NULL, area_id INT NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_plausibility_area_code_pzc ON encounter_plausibility_area_code (pzc)');
        $this->addSql('CREATE INDEX IDX_E54F0242BD0F409C ON encounter_plausibility_area_code (area_id)');
        $this->addSql('ALTER TABLE encounter_plausibility_area_code ADD CONSTRAINT FK_E54F0242BD0F409C FOREIGN KEY (area_id) REFERENCES encounter_plausibility_area (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE encounter_plausibility_area_code ADD CONSTRAINT chk_encounter_plausibility_area_code_pzc CHECK (pzc BETWEEN 0 AND 999)');

        $this->addSql('CREATE TABLE encounter_plausibility_area_diagram (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, points SMALLINT NOT NULL, area_id INT NOT NULL, diagram_id INT NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_encounter_plausibility_area_diagram_diagram ON encounter_plausibility_area_diagram (diagram_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_plausibility_area_diagram ON encounter_plausibility_area_diagram (area_id, diagram_id)');
        $this->addSql('CREATE INDEX IDX_318DDF8FBD0F409C ON encounter_plausibility_area_diagram (area_id)');
        $this->addSql('ALTER TABLE encounter_plausibility_area_diagram ADD CONSTRAINT FK_318DDF8FBD0F409C FOREIGN KEY (area_id) REFERENCES encounter_plausibility_area (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE encounter_plausibility_area_diagram ADD CONSTRAINT FK_318DDF8F2BE2E806 FOREIGN KEY (diagram_id) REFERENCES encounter_mts_diagram (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE encounter_plausibility_area_diagram ADD CONSTRAINT chk_encounter_plausibility_area_diagram_points CHECK (points BETWEEN 0 AND 3)');

        $this->addSql('CREATE TABLE encounter_plausibility_snapshot (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, status VARCHAR(16) NOT NULL, origin VARCHAR(16) NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, activated_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, retired_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, learned_from DATE DEFAULT NULL, learned_to DATE DEFAULT NULL, eligible_pairs INT DEFAULT NULL, learning_parameters JSONB DEFAULT NULL, report JSONB DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql("CREATE UNIQUE INDEX uniq_encounter_plausibility_snapshot_active ON encounter_plausibility_snapshot (status) WHERE ((status)::text = 'active'::text)");
        $this->addSql("ALTER TABLE encounter_plausibility_snapshot ADD CONSTRAINT chk_encounter_plausibility_snapshot_status CHECK (status IN ('draft', 'active', 'retired'))");
        $this->addSql("ALTER TABLE encounter_plausibility_snapshot ADD CONSTRAINT chk_encounter_plausibility_snapshot_origin CHECK (origin IN ('seed', 'learned'))");

        $this->addSql('CREATE TABLE encounter_plausibility_snapshot_code (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, pzc SMALLINT NOT NULL, area_code VARCHAR(64) NOT NULL, snapshot_id INT NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_plausibility_snapshot_code ON encounter_plausibility_snapshot_code (snapshot_id, pzc)');
        $this->addSql('CREATE INDEX IDX_9619D4987B39395E ON encounter_plausibility_snapshot_code (snapshot_id)');
        $this->addSql('ALTER TABLE encounter_plausibility_snapshot_code ADD CONSTRAINT FK_9619D4987B39395E FOREIGN KEY (snapshot_id) REFERENCES encounter_plausibility_snapshot (id) ON DELETE CASCADE NOT DEFERRABLE');

        $this->addSql('CREATE TABLE encounter_plausibility_cell (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, pzc SMALLINT DEFAULT NULL, area_code VARCHAR(64) DEFAULT NULL, diagram_code VARCHAR(64) NOT NULL, indicator_code VARCHAR(64) DEFAULT NULL, points SMALLINT NOT NULL, source VARCHAR(16) NOT NULL, positives INT NOT NULL, negatives INT NOT NULL, snapshot_id INT NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_encounter_plausibility_cell_snapshot ON encounter_plausibility_cell (snapshot_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_plausibility_cell_exact ON encounter_plausibility_cell (snapshot_id, pzc, diagram_code) WHERE ((pzc IS NOT NULL) AND (indicator_code IS NULL))');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_plausibility_cell_indicator ON encounter_plausibility_cell (snapshot_id, pzc, diagram_code, indicator_code) WHERE (indicator_code IS NOT NULL)');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_plausibility_cell_area ON encounter_plausibility_cell (snapshot_id, area_code, diagram_code) WHERE (area_code IS NOT NULL)');
        $this->addSql('ALTER TABLE encounter_plausibility_cell ADD CONSTRAINT FK_825C04117B39395E FOREIGN KEY (snapshot_id) REFERENCES encounter_plausibility_snapshot (id) ON DELETE CASCADE NOT DEFERRABLE');
        // A cell is keyed by exactly one of PZC or problem area; the indicator level needs an exact PZC; no negative points.
        $this->addSql('ALTER TABLE encounter_plausibility_cell ADD CONSTRAINT chk_encounter_plausibility_cell_key CHECK ((pzc IS NULL) <> (area_code IS NULL) AND (indicator_code IS NULL OR pzc IS NOT NULL))');
        $this->addSql('ALTER TABLE encounter_plausibility_cell ADD CONSTRAINT chk_encounter_plausibility_cell_points CHECK (points BETWEEN 0 AND 3)');
        $this->addSql('ALTER TABLE encounter_plausibility_cell ADD CONSTRAINT chk_encounter_plausibility_cell_counts CHECK (positives >= 0 AND negatives >= 0)');
        $this->addSql("ALTER TABLE encounter_plausibility_cell ADD CONSTRAINT chk_encounter_plausibility_cell_source CHECK (source IN ('curated', 'learned'))");
    }

    private function createVisits(): void
    {
        $this->addSql('CREATE TABLE ed_visit (visit_uid UUID NOT NULL, key_generation INT NOT NULL, visit_fingerprint VARCHAR(64) NOT NULL, anchor_source VARCHAR(16) NOT NULL, arrival_mode VARCHAR(32) DEFAULT NULL, arrival_route VARCHAR(16) NOT NULL, referral_source VARCHAR(32) DEFAULT NULL, admission_type VARCHAR(16) DEFAULT NULL, case_status VARCHAR(16) DEFAULT NULL, work_accident BOOLEAN DEFAULT NULL, tetanus_protected BOOLEAN DEFAULT NULL, isolation JSONB DEFAULT \'[]\' NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, ed_admission_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, first_assessment_contact_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, assessment_start_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, assessment_end_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, physician_target_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, first_physician_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, treatment_end_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, ed_discharge_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, admin_admission_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, admin_discharge_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, pre_inpatient_admission_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, mts_category VARCHAR(16) DEFAULT NULL, mts_diagram VARCHAR(64) DEFAULT NULL, mts_indicator VARCHAR(64) DEFAULT NULL, mts_pain_score SMALLINT DEFAULT NULL, retriage_category VARCHAR(16) DEFAULT NULL, retriage_diagram VARCHAR(64) DEFAULT NULL, retriage_indicator VARCHAR(64) DEFAULT NULL, retriage_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, disposition_code VARCHAR(32) DEFAULT NULL, disposition_care_level VARCHAR(16) DEFAULT NULL, vitals_reference VARCHAR(32) DEFAULT NULL, vitals_measured_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, vitals_bp_systolic SMALLINT DEFAULT NULL, vitals_bp_diastolic SMALLINT DEFAULT NULL, vitals_heart_rate SMALLINT DEFAULT NULL, vitals_temperature NUMERIC(4, 1) DEFAULT NULL, vitals_respiratory_rate SMALLINT DEFAULT NULL, vitals_glucose SMALLINT DEFAULT NULL, vitals_spo2 SMALLINT DEFAULT NULL, vitals_gcs SMALLINT DEFAULT NULL, encounter_id INT NOT NULL, hospital_id INT NOT NULL, import_id INT NOT NULL, admitting_department_id INT DEFAULT NULL, PRIMARY KEY (encounter_id))');
        $this->addSql('CREATE INDEX idx_ed_visit_hospital_route ON ed_visit (hospital_id, arrival_route)');
        $this->addSql('CREATE UNIQUE INDEX uniq_ed_visit_fingerprint ON ed_visit (hospital_id, key_generation, visit_fingerprint)');
        $this->addSql('CREATE UNIQUE INDEX uniq_ed_visit_uid ON ed_visit (visit_uid)');
        $this->addSql('CREATE INDEX IDX_FA54BD4663DBB69 ON ed_visit (hospital_id)');
        $this->addSql('CREATE INDEX IDX_FA54BD46B6A263D9 ON ed_visit (import_id)');
        $this->addSql('CREATE INDEX IDX_FA54BD46BD6EC305 ON ed_visit (admitting_department_id)');
        $this->addSql('ALTER TABLE ed_visit ADD CONSTRAINT FK_FA54BD46D6E2FADC FOREIGN KEY (encounter_id) REFERENCES encounter (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE ed_visit ADD CONSTRAINT FK_FA54BD4663DBB69 FOREIGN KEY (hospital_id) REFERENCES hospital (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE ed_visit ADD CONSTRAINT FK_FA54BD46B6A263D9 FOREIGN KEY (import_id) REFERENCES import (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE ed_visit ADD CONSTRAINT FK_FA54BD46BD6EC305 FOREIGN KEY (admitting_department_id) REFERENCES department (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE ed_visit ADD CONSTRAINT chk_ed_visit_key_generation CHECK (key_generation >= 1)');
        $this->addSql('ALTER TABLE ed_visit ADD CONSTRAINT chk_ed_visit_arrival_route CHECK (arrival_route = CASE WHEN arrival_mode IN (\'ambulance\', \'patient_transport\', \'physician_vehicle\') THEN \'ems\' WHEN arrival_mode = \'self\' THEN \'self\' ELSE \'unknown\' END)');
        $this->addSql('ALTER TABLE ed_visit ADD CONSTRAINT chk_ed_visit_care_level CHECK (disposition_care_level IS NULL OR disposition_code IN (\'admitted\', \'transferred_external\'))');
        $this->addSql('ALTER TABLE ed_visit ADD CONSTRAINT chk_ed_visit_tetanus_protected CHECK (tetanus_protected IS NULL OR tetanus_protected)');
        $this->addSql('ALTER TABLE ed_visit ADD CONSTRAINT chk_ed_visit_vitals_measured_at CHECK (vitals_measured_at IS NULL OR vitals_reference = \'admission_measurement\')');
        $this->addSql('ALTER TABLE ed_visit ADD CONSTRAINT chk_ed_visit_work_accident CHECK (work_accident IS NULL OR work_accident)');
        $this->addSql('CREATE TABLE encounter_suspected_duplicate (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, line_number INT NOT NULL, anchor_difference_minutes SMALLINT NOT NULL, anchor_source VARCHAR(16) NOT NULL, existing_anchor_source VARCHAR(16) NOT NULL, import_id INT NOT NULL, encounter_id INT NOT NULL, existing_encounter_id INT NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_encounter_suspected_duplicate_import ON encounter_suspected_duplicate (import_id)');
        $this->addSql('CREATE INDEX IDX_73CA3C7FD6E2FADC ON encounter_suspected_duplicate (encounter_id)');
        $this->addSql('CREATE INDEX IDX_73CA3C7F5D2025AB ON encounter_suspected_duplicate (existing_encounter_id)');
        $this->addSql('ALTER TABLE encounter_suspected_duplicate ADD CONSTRAINT FK_SUSPECTED_IMPORT FOREIGN KEY (import_id) REFERENCES import (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE encounter_suspected_duplicate ADD CONSTRAINT FK_SUSPECTED_ENCOUNTER FOREIGN KEY (encounter_id) REFERENCES encounter (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE encounter_suspected_duplicate ADD CONSTRAINT FK_SUSPECTED_EXISTING FOREIGN KEY (existing_encounter_id) REFERENCES encounter (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE encounter_suspected_duplicate ADD CONSTRAINT chk_encounter_suspected_duplicate_minutes CHECK (anchor_difference_minutes BETWEEN 0 AND 15)');
    }

    private function createMatches(): void
    {
        $this->addSql('CREATE TABLE encounter_match (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, status VARCHAR(16) NOT NULL, conflict BOOLEAN DEFAULT false NOT NULL, score DOUBLE PRECISION DEFAULT NULL, points SMALLINT DEFAULT NULL, contributions JSONB DEFAULT \'{}\' NOT NULL, pass SMALLINT DEFAULT NULL, matcher_version VARCHAR(16) DEFAULT NULL, time_anchor VARCHAR(16) NOT NULL, time_difference_minutes INT NOT NULL, decided_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, hospital_id INT NOT NULL, allocation_id INT NOT NULL, encounter_id INT NOT NULL, decided_by_id INT DEFAULT NULL, plausibility_snapshot_id INT DEFAULT NULL, plausibility_level VARCHAR(8) DEFAULT NULL, plausibility_decisive BOOLEAN DEFAULT false NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_479AD88363DBB69 ON encounter_match (hospital_id)');
        $this->addSql('CREATE INDEX IDX_479AD8839C83F4B2 ON encounter_match (allocation_id)');
        $this->addSql('CREATE INDEX IDX_479AD883E26B496B ON encounter_match (decided_by_id)');
        $this->addSql('CREATE INDEX idx_encounter_match_encounter ON encounter_match (encounter_id)');
        $this->addSql('CREATE INDEX idx_encounter_match_hospital_status ON encounter_match (hospital_id, status)');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_match_pair ON encounter_match (allocation_id, encounter_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_match_effective_allocation ON encounter_match (allocation_id) WHERE ((status)::text = ANY (ARRAY[(\'auto_accepted\'::character varying)::text, (\'confirmed\'::character varying)::text]))');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_match_effective_encounter ON encounter_match (encounter_id) WHERE ((status)::text = ANY (ARRAY[(\'auto_accepted\'::character varying)::text, (\'confirmed\'::character varying)::text]))');
        $this->addSql('ALTER TABLE encounter_match ADD CONSTRAINT FK_ENCOUNTER_MATCH_HOSPITAL FOREIGN KEY (hospital_id) REFERENCES hospital (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE encounter_match ADD CONSTRAINT FK_ENCOUNTER_MATCH_ALLOCATION FOREIGN KEY (allocation_id) REFERENCES allocation (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE encounter_match ADD CONSTRAINT FK_ENCOUNTER_MATCH_ENCOUNTER FOREIGN KEY (encounter_id) REFERENCES encounter (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE encounter_match ADD CONSTRAINT FK_ENCOUNTER_MATCH_DECIDED_BY FOREIGN KEY (decided_by_id) REFERENCES "user" (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE encounter_match ADD CONSTRAINT chk_encounter_match_status CHECK (status IN (\'auto_accepted\', \'proposed\', \'confirmed\', \'rejected\'))');
        $this->addSql('ALTER TABLE encounter_match ADD CONSTRAINT chk_encounter_match_score CHECK (score IS NULL OR score BETWEEN 0 AND 1)');
        $this->addSql('ALTER TABLE encounter_match ADD CONSTRAINT chk_encounter_match_time_anchor CHECK (time_anchor IN (\'admission\', \'assessment\'))');
        $this->addSql('ALTER TABLE encounter_match ADD CONSTRAINT chk_encounter_match_decision CHECK ((status IN (\'confirmed\', \'rejected\')) = (decided_at IS NOT NULL))');
        $this->addSql('ALTER TABLE encounter_match ADD CONSTRAINT FK_ENCOUNTER_MATCH_PLAUSIBILITY_SNAPSHOT FOREIGN KEY (plausibility_snapshot_id) REFERENCES encounter_plausibility_snapshot (id) NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_479AD883EC4904C6 ON encounter_match (plausibility_snapshot_id)');
    }

    private function createValidation(): void
    {
        $this->addSql('CREATE TABLE encounter_validation_item (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, position SMALLINT NOT NULL, stratum VARCHAR(24) NOT NULL, band VARCHAR(16) DEFAULT NULL, sampled_status VARCHAR(16) DEFAULT NULL, score DOUBLE PRECISION DEFAULT NULL, points SMALLINT DEFAULT NULL, pass SMALLINT DEFAULT NULL, matcher_version VARCHAR(16) DEFAULT NULL, verdict VARCHAR(16) DEFAULT NULL, decided_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, sample_id INT NOT NULL, allocation_id INT DEFAULT NULL, encounter_id INT DEFAULT NULL, decided_by_id INT DEFAULT NULL, replacement_encounter_id INT DEFAULT NULL, plausibility_snapshot_id INT DEFAULT NULL, plausibility_decisive BOOLEAN DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_encounter_validation_item_sample ON encounter_validation_item (sample_id, position)');
        $this->addSql('CREATE INDEX idx_encounter_validation_item_allocation ON encounter_validation_item (allocation_id)');
        $this->addSql('CREATE INDEX idx_encounter_validation_item_encounter ON encounter_validation_item (encounter_id)');
        $this->addSql('CREATE INDEX IDX_7DE65A021B1FEA20 ON encounter_validation_item (sample_id)');
        $this->addSql('CREATE INDEX IDX_7DE65A02E26B496B ON encounter_validation_item (decided_by_id)');
        $this->addSql('CREATE TABLE encounter_validation_sample (id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL, period_from DATE NOT NULL, period_to DATE NOT NULL, sample_size SMALLINT NOT NULL, seed INT NOT NULL, matcher_version VARCHAR(16) NOT NULL, score_bands JSON NOT NULL, population JSONB NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, hospital_id INT NOT NULL, created_by_id INT DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_encounter_validation_sample_hospital ON encounter_validation_sample (hospital_id)');
        $this->addSql('CREATE INDEX IDX_D7C625CEB03A8386 ON encounter_validation_sample (created_by_id)');
        $this->addSql('ALTER TABLE encounter_validation_item ADD CONSTRAINT FK_7DE65A021B1FEA20 FOREIGN KEY (sample_id) REFERENCES encounter_validation_sample (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE encounter_validation_item ADD CONSTRAINT FK_7DE65A029C83F4B2 FOREIGN KEY (allocation_id) REFERENCES allocation (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE encounter_validation_item ADD CONSTRAINT FK_7DE65A02D6E2FADC FOREIGN KEY (encounter_id) REFERENCES encounter (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE encounter_validation_item ADD CONSTRAINT FK_7DE65A02E26B496B FOREIGN KEY (decided_by_id) REFERENCES "user" (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE encounter_validation_sample ADD CONSTRAINT FK_D7C625CE63DBB69 FOREIGN KEY (hospital_id) REFERENCES hospital (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE encounter_validation_sample ADD CONSTRAINT FK_D7C625CEB03A8386 FOREIGN KEY (created_by_id) REFERENCES "user" (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE encounter_validation_item ADD CONSTRAINT chk_encounter_validation_item_stratum CHECK (stratum IN (\'automatic\', \'proposal\', \'unlinked_allocation\', \'unlinked_visit\'))');
        $this->addSql('ALTER TABLE encounter_validation_item ADD CONSTRAINT chk_encounter_validation_item_verdict CHECK (verdict IS NULL OR verdict IN (\'correct\', \'wrong\', \'unclear\', \'missed\', \'no_partner\'))');
        $this->addSql('ALTER TABLE encounter_validation_item ADD CONSTRAINT chk_encounter_validation_item_decision CHECK ((verdict IS NOT NULL) = (decided_at IS NOT NULL))');
        $this->addSql('ALTER TABLE encounter_validation_item ADD CONSTRAINT FK_ENCOUNTER_VALIDATION_ITEM_PLAUSIBILITY_SNAPSHOT FOREIGN KEY (plausibility_snapshot_id) REFERENCES encounter_plausibility_snapshot (id) NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_7DE65A02EC4904C6 ON encounter_validation_item (plausibility_snapshot_id)');
        $this->addSql('CREATE INDEX IDX_7DE65A028217D858 ON encounter_validation_item (replacement_encounter_id)');
        $this->addSql('ALTER TABLE encounter_validation_item ADD CONSTRAINT FK_7DE65A028217D858 FOREIGN KEY (replacement_encounter_id) REFERENCES encounter (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql("ALTER TABLE encounter_validation_item ADD CONSTRAINT chk_encounter_validation_item_replacement CHECK (replacement_encounter_id IS NULL OR verdict = 'wrong')");
    }

    private function seedMtsCatalog(): void
    {
        foreach (['diagram' => self::DIAGRAMS, 'indicator' => self::INDICATORS] as $kind => $entries) {
            foreach ($entries as $code => [$germanName, $englishName]) {
                $this->addSql(
                    \sprintf("INSERT INTO encounter_mts_%s (code, german_name, english_name, source, status, created_at) VALUES (:code, :german_name, :english_name, 'orbis_export', 'curated', LOCALTIMESTAMP(0))", $kind),
                    ['code' => $code, 'german_name' => $germanName, 'english_name' => $englishName],
                );
            }
        }
    }

    private function seedPlausibility(): void
    {
        foreach (self::AREAS as $code => [$germanName, $englishName, $pzcCodes, $diagrams]) {
            $this->addSql(
                'INSERT INTO encounter_plausibility_area (code, german_name, english_name, created_at) VALUES (:code, :german_name, :english_name, LOCALTIMESTAMP(0))',
                ['code' => $code, 'german_name' => $germanName, 'english_name' => $englishName],
            );
            foreach ($pzcCodes as $pzc) {
                $this->addSql(
                    'INSERT INTO encounter_plausibility_area_code (area_id, pzc) SELECT id, :pzc FROM encounter_plausibility_area WHERE code = :code',
                    ['pzc' => $pzc, 'code' => $code],
                );
            }

            foreach ($diagrams as $diagram) {
                // Fails on a diagram missing from the catalog seed (NOT NULL diagram_id).
                $this->addSql(
                    'INSERT INTO encounter_plausibility_area_diagram (area_id, diagram_id, points) VALUES ((SELECT id FROM encounter_plausibility_area WHERE code = :area), (SELECT id FROM encounter_mts_diagram WHERE code = :diagram), :points)',
                    ['area' => $code, 'diagram' => $diagram, 'points' => self::SEED_POINTS],
                );
            }
        }

        // The seed draft, built like PlausibilitySnapshotBuilder::buildFromAreas().
        $this->addSql("INSERT INTO encounter_plausibility_snapshot (status, origin, created_at) VALUES ('draft', 'seed', LOCALTIMESTAMP(0))");
        $this->addSql('INSERT INTO encounter_plausibility_snapshot_code (snapshot_id, pzc, area_code) SELECT (SELECT MAX(id) FROM encounter_plausibility_snapshot), c.pzc, a.code FROM encounter_plausibility_area_code c JOIN encounter_plausibility_area a ON a.id = c.area_id');
        $this->addSql("INSERT INTO encounter_plausibility_cell (snapshot_id, pzc, area_code, diagram_code, indicator_code, points, source, positives, negatives) SELECT (SELECT MAX(id) FROM encounter_plausibility_snapshot), NULL, a.code, d.code, NULL, r.points, 'curated', 0, 0 FROM encounter_plausibility_area_diagram r JOIN encounter_plausibility_area a ON a.id = r.area_id JOIN encounter_mts_diagram d ON d.id = r.diagram_id");
        $this->addSql("INSERT INTO encounter_plausibility_cell (snapshot_id, pzc, area_code, diagram_code, indicator_code, points, source, positives, negatives) SELECT (SELECT MAX(id) FROM encounter_plausibility_snapshot), c.pzc, NULL, d.code, NULL, r.points, 'curated', 0, 0 FROM encounter_plausibility_area_code c JOIN encounter_plausibility_area_diagram r ON r.area_id = c.area_id JOIN encounter_mts_diagram d ON d.id = r.diagram_id");
    }
}
