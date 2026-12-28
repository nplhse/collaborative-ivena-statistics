<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stores the pathogens read from the IVENA free text (ADR 054, #2557): the codes of the positive list and whether an
 * infection pattern names something on no list. Adds empty columns; existing allocations are filled by
 * `app:allocation:extract-free-text --apply`, which reads them again because the extractor version rises to 2.
 */
final class Version20261216071455 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add allocation.free_text_pathogens and allocation.free_text_unknown_pathogen (#2557)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE allocation ADD free_text_pathogens JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE allocation ADD free_text_unknown_pathogen BOOLEAN DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE allocation DROP free_text_unknown_pathogen');
        $this->addSql('ALTER TABLE allocation DROP free_text_pathogens');
    }
}
