<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Encounters keep the age as the source documents it (#1981): 0 for infants and ages above 99, up to 130 against
 * typos. Before, the check followed IVENA's 1–99. Existing rows all lie within 1–99.
 */
final class Version20261201220111 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Allow encounter ages 0–130 instead of 1–99.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE encounter DROP CONSTRAINT chk_encounter_age');
        $this->addSql('ALTER TABLE encounter ADD CONSTRAINT chk_encounter_age CHECK (age BETWEEN 0 AND 130)');
    }

    /**
     * Fails while encounters with age 0 or above 99 exist.
     */
    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE encounter DROP CONSTRAINT chk_encounter_age');
        $this->addSql('ALTER TABLE encounter ADD CONSTRAINT chk_encounter_age CHECK (age BETWEEN 1 AND 99)');
    }
}
