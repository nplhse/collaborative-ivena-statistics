<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Checkpoint of the scheduler (#1833) in the database instead of var/cache, so that it survives cache clears and
 * deploys. The table belongs to the cache adapter `app.scheduler.state_cache`; it starts empty, and the scheduler
 * starts from "now" once more after this deploy.
 */
final class Version20261128201352 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add scheduler_state for the persistent scheduler checkpoint.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE scheduler_state (item_id VARCHAR(255) NOT NULL, item_data BYTEA NOT NULL, item_lifetime INT DEFAULT NULL, item_time INT NOT NULL, PRIMARY KEY (item_id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE scheduler_state');
    }
}
