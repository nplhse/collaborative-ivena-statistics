<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Feedback replies (#2395): an entry records when and by whom it was marked as answered. Existing entries stay
 * unanswered, also those with status "done"; nobody knows when or by whom they were answered.
 */
final class Version20261209123359 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add answered_at and answered_by_id to feedback.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE feedback ADD answered_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE feedback ADD answered_by_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE feedback ADD CONSTRAINT FK_D22944582FC55A77 FOREIGN KEY (answered_by_id) REFERENCES "user" (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_D22944582FC55A77 ON feedback (answered_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE feedback DROP CONSTRAINT FK_D22944582FC55A77');
        $this->addSql('DROP INDEX IDX_D22944582FC55A77');
        $this->addSql('ALTER TABLE feedback DROP answered_by_id');
        $this->addSql('ALTER TABLE feedback DROP answered_at');
    }
}
