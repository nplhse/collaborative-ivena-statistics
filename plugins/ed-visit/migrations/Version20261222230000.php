<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The encounter fact source of the ED visit for the Analysis Explorer (ADR 059, #2845). It has one row per visit: the
 * key of `ed_visit` is the encounter, the alias is unique per kind and code, and an encounter has at most one effective
 * match (partial unique index).
 *
 * The MTS category, the MTS diagram and the target time are empty while the link is an automatic one that the
 * plausibility bonus decided: the bonus reads the PZC and the diagram, so such links would overstate their agreement
 * (#1156). A confirmed link keeps the values.
 */
final class Version20261222230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the view ed_visit_facts with the dimensions of the ED visit for the Analysis Explorer (#2845)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE VIEW ed_visit_facts AS
            SELECT
                encounter_id,
                mts_category,
                mts_diagram,
                case_status,
                disposition,
                care_level,
                CASE
                    WHEN minutes_from_admission IS NULL OR minutes_from_admission NOT BETWEEN 0 AND 1440 THEN NULL
                    WHEN minutes_from_admission <= 10 THEN 'up_to_10'
                    WHEN minutes_from_admission <= 30 THEN '11_to_30'
                    WHEN minutes_from_admission <= 60 THEN '31_to_60'
                    WHEN minutes_from_admission <= 120 THEN '61_to_120'
                    WHEN minutes_from_admission <= 240 THEN '121_to_240'
                    ELSE 'over_240'
                END AS time_to_physician_class,
                CASE
                    WHEN target_minutes IS NULL OR minutes_from_assessment IS NULL OR minutes_from_assessment NOT BETWEEN -1440 AND 1440 THEN NULL
                    WHEN minutes_from_assessment <= target_minutes THEN 'yes'
                    ELSE 'no'
                END AS physician_within_target
            FROM (
                SELECT
                    v.encounter_id,
                    CASE WHEN m.id IS NULL THEN v.mts_category END AS mts_category,
                    CASE WHEN m.id IS NULL THEN COALESCE(a.target_code, v.mts_diagram) END AS mts_diagram,
                    v.case_status,
                    v.disposition_code AS disposition,
                    v.disposition_care_level AS care_level,
                    FLOOR(EXTRACT(EPOCH FROM v.first_physician_at - v.ed_admission_at) / 60)::int AS minutes_from_admission,
                    FLOOR(EXTRACT(EPOCH FROM v.first_physician_at - v.first_assessment_contact_at) / 60)::int AS minutes_from_assessment,
                    CASE WHEN m.id IS NULL THEN
                        CASE v.mts_category
                            WHEN 'red' THEN 0
                            WHEN 'orange' THEN 10
                            WHEN 'yellow' THEN 30
                            WHEN 'green' THEN 90
                            WHEN 'blue' THEN 120
                        END
                    END AS target_minutes
                FROM ed_visit v
                LEFT JOIN encounter_mts_alias a ON a.kind = 'diagram' AND a.code = v.mts_diagram
                LEFT JOIN encounter_match m ON m.encounter_id = v.encounter_id AND m.status = 'auto_accepted' AND m.plausibility_decisive
            ) AS visit
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW ed_visit_facts');
    }
}
