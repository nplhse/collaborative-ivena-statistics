<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Proposals marked "previously confirmed" (ADR 050, #2108): a confirmed link of an ED visit whose fingerprint changed
 * on a reprocess is offered again as a proposal that matcher runs keep and that reserves both sides. The carry-over
 * report counts the replaced visits of an `ed_visit` reprocess.
 */
final class Version20261206185229 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'encounter_match.previously_confirmed, encounter_match_carry_over.replaced_visits';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE encounter_match ADD previously_confirmed BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE encounter_match_carry_over ADD replaced_visits INT DEFAULT 0 NOT NULL');
        // A proposal marked "previously confirmed" keeps who confirmed it and when as provenance.
        $this->addSql('ALTER TABLE encounter_match DROP CONSTRAINT chk_encounter_match_decision');
        $this->addSql("ALTER TABLE encounter_match ADD CONSTRAINT chk_encounter_match_decision CHECK ((status IN ('confirmed', 'rejected') OR previously_confirmed) = (decided_at IS NOT NULL))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE encounter_match DROP CONSTRAINT chk_encounter_match_decision');
        $this->addSql("UPDATE encounter_match SET decided_at = NULL, decided_by_id = NULL WHERE status = 'proposed'");
        $this->addSql("ALTER TABLE encounter_match ADD CONSTRAINT chk_encounter_match_decision CHECK ((status IN ('confirmed', 'rejected')) = (decided_at IS NOT NULL))");
        $this->addSql('ALTER TABLE encounter_match_carry_over DROP replaced_visits');
        $this->addSql('ALTER TABLE encounter_match DROP previously_confirmed');
    }
}
