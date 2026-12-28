<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Encounters name the patient's gender like allocations do (#2934): the column `encounter.sex` becomes `gender`.
 */
final class Version20261220231419 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rename encounter.sex to encounter.gender (#2934)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE encounter RENAME COLUMN sex TO gender');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE encounter RENAME COLUMN gender TO sex');
    }
}
