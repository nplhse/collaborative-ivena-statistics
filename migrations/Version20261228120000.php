<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Installs the release v0.5 of the "What's new for you" card (#3228, #3199, #2997): accounts created before this migration runs see
 * its items (allocation list, overview, Analysis Explorer, submission rhythm). Inserts one row; changes no other data.
 */
final class Version20261228120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Install the What\'s new release v0.5 (#3228, #3199, #2997)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO whats_new_release (release_key, installed_at) VALUES ('v0.5', LOCALTIMESTAMP(0))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM whats_new_release WHERE release_key = 'v0.5'");
    }
}
