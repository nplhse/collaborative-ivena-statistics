<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Submission rhythm chosen per hospital (#2101, ADR 050): monthly, quarterly or yearly. Existing hospitals keep NULL
 * (not chosen), so their reminder and upload cycle stay as they are until an owner or administrator sets a rhythm.
 */
final class Version20261206212616 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the nullable submission rhythm to hospitals (#2101)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE hospital ADD submission_rhythm VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE hospital DROP submission_rhythm');
    }
}
