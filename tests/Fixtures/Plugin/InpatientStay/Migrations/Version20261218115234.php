<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218115234 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add test_visit.decided_by_id, a reference to an account for the personal data hook (#2464)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE test_visit ADD decided_by_id INT DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_test_visit_decided_by ON test_visit (decided_by_id)');
        $this->addSql('ALTER TABLE test_visit ADD CONSTRAINT fk_test_visit_decided_by FOREIGN KEY (decided_by_id) REFERENCES "user" (id) NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE test_visit DROP CONSTRAINT fk_test_visit_decided_by');
        $this->addSql('DROP INDEX idx_test_visit_decided_by');
        $this->addSql('ALTER TABLE test_visit DROP decided_by_id');
    }
}
