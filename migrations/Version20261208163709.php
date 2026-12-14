<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Format profile of an import's source file (#1993). Stays null for existing imports until a run reads their file
 * again.
 */
final class Version20261208163709 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add import.format_profile for the format facts of the source file (#1993).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import ADD format_profile JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import DROP format_profile');
    }
}
