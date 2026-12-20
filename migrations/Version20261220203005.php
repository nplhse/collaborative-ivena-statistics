<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Plugin keys with the Composer package that declared them first (ADR 059, #2899). `app:plugin:status` fills the
 * table; it starts empty.
 */
final class Version20261220203005 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the table of recorded plugin keys (#2899)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE plugin_key (plugin_key VARCHAR(32) NOT NULL, package VARCHAR(255) NOT NULL, first_seen_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (plugin_key))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE plugin_key');
    }
}
