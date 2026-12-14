<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Upload authority of hospital assignment requests (#2453): the language the requester confirmed in, stored with the
 * upload authority on approval. Adds one nullable column; existing requests keep null and fall back to the account
 * language. Changes no data.
 */
final class Version20261211205209 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the language of the upload authority confirmation on hospital assignment requests (#2453)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE hospital_assignment_request ADD upload_authority_locale VARCHAR(8) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE hospital_assignment_request DROP upload_authority_locale');
    }
}
