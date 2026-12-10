<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Blog and research comments record when an administrator redacted their text (ADR 052, section 6).
 */
final class Version20261210092953 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record the redaction of blog and research comments (ADR 052)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE data_request_comment ADD redacted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE post_comment ADD redacted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE data_request_comment DROP redacted_at');
        $this->addSql('ALTER TABLE post_comment DROP redacted_at');
    }
}
