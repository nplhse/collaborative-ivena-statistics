<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Encounter grants per plugin (ADR 059, #2900). A grant applies to all plugins of the hospital (plugin_key NULL) or to
 * one plugin. Existing grants keep plugin_key NULL and so apply to all plugins, also to plugins installed later: a
 * deliberate decision that keeps every current permission unchanged. A user has at most one grant per hospital for
 * all plugins and one per hospital and plugin.
 */
final class Version20261220212621 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Limit encounter grants to single plugins; existing grants apply to all plugins (#2900)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE encounter_access_grant ADD plugin_key VARCHAR(32) DEFAULT NULL');
        $this->addSql('DROP INDEX uniq_encounter_access_grant_hospital_user');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_access_grant_all_plugins ON encounter_access_grant (hospital_id, user_id) WHERE (plugin_key IS NULL)');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_access_grant_plugin ON encounter_access_grant (hospital_id, user_id, plugin_key) WHERE (plugin_key IS NOT NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            false !== $this->connection->fetchOne('SELECT 1 FROM encounter_access_grant WHERE plugin_key IS NOT NULL LIMIT 1'),
            'Encounter grants limited to a single plugin exist. Delete or widen them before reverting this migration.',
        );

        $this->addSql('DROP INDEX uniq_encounter_access_grant_plugin');
        $this->addSql('DROP INDEX uniq_encounter_access_grant_all_plugins');
        $this->addSql('CREATE UNIQUE INDEX uniq_encounter_access_grant_hospital_user ON encounter_access_grant (hospital_id, user_id)');
        $this->addSql('ALTER TABLE encounter_access_grant DROP plugin_key');
    }
}
