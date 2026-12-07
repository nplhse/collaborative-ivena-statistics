<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The in-app text of the submission reminder names the period by its unit (#2101): `periodUnit` selects month,
 * quarter or year. Reminders stored before that have no unit and asked for a month, so they get `month`; without
 * the parameter the ICU select of the text would not render.
 */
final class Version20261207110120 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add periodUnit "month" to stored submission reminder notifications (#2101)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
UPDATE notification
SET parameters = (parameters::jsonb || '{"periodUnit": "month"}'::jsonb)::json
WHERE type = 'engagement.monthly_reminder'
  AND parameters::jsonb -> 'periodUnit' IS NULL
SQL);
    }

    public function down(Schema $schema): void
    {
        // The unit is derived data; removing it again would break the rendering of the new text.
    }
}
