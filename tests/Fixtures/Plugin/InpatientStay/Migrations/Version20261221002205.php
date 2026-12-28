<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221002205 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the encounter fact source test_inpatient_stay_facts, the earliest stay of each encounter (#2845)';
    }

    public function up(Schema $schema): void
    {
        // An encounter may have several stays; statistics count one row per encounter (ADR 059, "Scalar only").
        $this->addSql(<<<'SQL'
            CREATE VIEW test_inpatient_stay_facts AS
            SELECT
                encounter_id,
                minutes AS length_of_stay_minutes,
                CASE
                    WHEN minutes IS NULL OR minutes < 0 THEN NULL
                    WHEN minutes < 4320 THEN 'under_3_days'
                    WHEN minutes < 10080 THEN '3_to_7_days'
                    ELSE 'from_7_days'
                END AS length_of_stay_class
            FROM (
                SELECT DISTINCT ON (encounter_id)
                    encounter_id,
                    FLOOR(EXTRACT(EPOCH FROM discharged_at - admitted_at) / 60)::int AS minutes
                FROM test_inpatient_stay
                WHERE encounter_id IS NOT NULL
                ORDER BY encounter_id, admitted_at, id
            ) AS stay
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW test_inpatient_stay_facts');
    }
}
