<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Marker of removed accounts (#553, ADR 052). No existing account is marked.
 */
final class Version20261209231844 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add user.deleted_at for accounts removed by pseudonymisation in place (#553, ADR 052)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" DROP deleted_at');
    }
}
