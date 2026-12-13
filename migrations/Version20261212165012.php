<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Installs the release v0.4 of the "What's new for you" card (#2477): accounts created before this migration runs see
 * its items (submission rhythm, personal data overview). Inserts one row; changes no other data.
 */
final class Version20261212165012 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Install the What\'s new release v0.4 (#2477)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO whats_new_release (release_key, installed_at) VALUES ('v0.4', LOCALTIMESTAMP(0))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM whats_new_release WHERE release_key = 'v0.4'");
    }
}
