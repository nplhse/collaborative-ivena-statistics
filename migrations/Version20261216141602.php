<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Rows of other hospitals and unknown IVENA short names found by an allocation run (#2647).
 */
final class Version20261216141602 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add import.short_name_report for rows of other hospitals and unknown IVENA short names (#2647)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import ADD short_name_report JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import DROP short_name_report');
    }
}
