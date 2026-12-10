<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A hospital records a running and a finished removal of its data (#1539, ADR 052 section 9); no data changes.
 */
final class Version20261210110940 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the removal of a hospital\'s data (#1539)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE hospital ADD data_removal_requested_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE hospital ADD data_removed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE hospital DROP data_removal_requested_at');
        $this->addSql('ALTER TABLE hospital DROP data_removed_at');
    }
}
