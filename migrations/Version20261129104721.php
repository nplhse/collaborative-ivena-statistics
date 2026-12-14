<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Documents the daily consistency check of the overview materialized views (#578) on the views themselves. The
 * release adds the scheduler job `statistics_mv_consistency`; this migration also marks the deploy, so the job is not
 * reported overdue before its first run (docs/05-operations/health-check.md).
 */
final class Version20261129104721 extends AbstractMigration
{
    private const array VIEWS = [
        'mv_projection_state_hospital_count',
        'mv_projection_dispatch_area_hospital_count',
        'mv_projection_hospital_dimensions',
    ];

    public function getDescription(): string
    {
        return 'Comment the overview materialized views with their daily consistency check.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::VIEWS as $view) {
            $this->addSql(sprintf(
                "COMMENT ON MATERIALIZED VIEW %s IS 'Derived from allocation_stats_projection; compared and refreshed daily by statistics_mv_consistency (#578).'",
                $view,
            ));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::VIEWS as $view) {
            $this->addSql(sprintf('COMMENT ON MATERIALIZED VIEW %s IS NULL', $view));
        }
    }
}
