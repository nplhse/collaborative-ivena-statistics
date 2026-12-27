<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * "I-" means "not infectious" (#3413), but it was stored like an infection. The projection is corrected here as well, so
 * no rebuild is needed. No materialized view reads the column. The catalog entry "I-" itself stays.
 */
final class Version20261227222922 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remove the infection "I-" (not infectious) from allocations, MCI cases and the statistics projection';
    }

    public function up(Schema $schema): void
    {
        foreach (['allocation', 'mci_case', 'allocation_stats_projection'] as $table) {
            $this->addSql(sprintf("UPDATE %s SET infection_id = NULL WHERE infection_id IN (SELECT id FROM infection WHERE name = 'I-')", $table));
        }
    }

    public function down(Schema $schema): void
    {
        // The corrected rows are not recorded, so they cannot be restored. An older release works without them.
    }
}
