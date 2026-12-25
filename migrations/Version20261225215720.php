<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225215720 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mark imports copied from another hospital, which do not give access to the shared source file (#3287)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import ADD copied_from_other_hospital BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE import DROP copied_from_other_hospital');
    }
}
