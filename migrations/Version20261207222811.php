<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Index for the default sort of the admin allocation list (`createdAt` descending, #1197). Built concurrently, so
 * imports keep writing allocations while it is created.
 */
final class Version20261207222811 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add idx_allocation_created_at for the admin allocation list sort (#1197).';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_allocation_created_at ON allocation (created_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS idx_allocation_created_at');
    }
}
