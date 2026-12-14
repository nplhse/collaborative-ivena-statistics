<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A negative transport duration (arrival before creation) is a missing transport time (#1787). The projection stores
 * NULL for it, also for durations that rounded to 0 minutes, and existing rows are corrected here, so no projection
 * rebuild is needed. No materialized view reads the column.
 */
final class Version20261130233841 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store NULL as transport time for negative durations in allocation_stats_projection.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE allocation_stats_projection ALTER transport_time_minutes DROP NOT NULL');
        $this->addSql('UPDATE allocation_stats_projection SET transport_time_minutes = NULL WHERE arrival_at < created_at');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('UPDATE allocation_stats_projection SET transport_time_minutes = ROUND(EXTRACT(EPOCH FROM (arrival_at - created_at)) / 60)::INT WHERE transport_time_minutes IS NULL');
        $this->addSql('ALTER TABLE allocation_stats_projection ALTER transport_time_minutes SET NOT NULL');
    }
}
