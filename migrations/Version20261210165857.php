<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Raw data retention of imports (#1574): when the source file and rejected rows were removed, and the reject reasons
 * kept as counts. Adds two nullable columns; changes no data.
 */
final class Version20261210165857 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the removal of import raw data after the retention period (#1574)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import ADD raw_data_removed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE import ADD reject_reason_counts JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import DROP raw_data_removed_at');
        $this->addSql('ALTER TABLE import DROP reject_reason_counts');
    }
}
