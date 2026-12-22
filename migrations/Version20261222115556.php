<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222115556 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rename the table of recorded plugin keys to plugin and add the data table list of each plugin (#2888)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plugin_key RENAME TO plugin');
        $this->addSql('ALTER INDEX plugin_key_pkey RENAME TO plugin_pkey');
        $this->addSql("ALTER TABLE plugin ADD data_tables JSON DEFAULT '[]' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plugin DROP data_tables');
        $this->addSql('ALTER INDEX plugin_pkey RENAME TO plugin_key_pkey');
        $this->addSql('ALTER TABLE plugin RENAME TO plugin_key');
    }
}
