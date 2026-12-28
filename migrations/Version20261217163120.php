<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Correlation id of the Messenger message a job run belongs to (#2701). Rows written before this migration stay null.
 */
final class Version20261217163120 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add job_run.correlation_id.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE job_run ADD correlation_id VARCHAR(64) DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_job_run_correlation ON job_run (correlation_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_job_run_correlation');
        $this->addSql('ALTER TABLE job_run DROP correlation_id');
    }
}
