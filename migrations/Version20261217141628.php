<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Highest peak memory of one handling attempt per message class, transport and bucket (#2702). Rows written before
 * this migration keep 0, because their peak was not measured.
 */
final class Version20261217141628 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add messenger_metric.memory_peak_bytes_max.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE messenger_metric ADD memory_peak_bytes_max BIGINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE messenger_metric DROP memory_peak_bytes_max');
    }
}
