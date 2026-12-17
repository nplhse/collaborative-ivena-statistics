<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * New email address of an account until it is confirmed (#2712); the current address stays in `email` until then.
 */
final class Version20261217132340 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add user.pending_email.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" ADD pending_email VARCHAR(180) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE "user" DROP pending_email');
    }
}
