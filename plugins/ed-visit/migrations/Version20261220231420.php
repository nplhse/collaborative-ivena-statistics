<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The matcher feature `sex` is named `gender` (#2934): stored points per feature of matches and of carried-over
 * decisions use the new key.
 */
final class Version20261220231420 extends AbstractMigration
{
    private const array TABLES = ['encounter_match', 'encounter_match_carry_over_item'];

    public function getDescription(): string
    {
        return 'Rename the contribution key sex to gender in encounter_match and encounter_match_carry_over_item (#2934)';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql("UPDATE {$table} SET contributions = (contributions - 'sex') || jsonb_build_object('gender', contributions -> 'sex') WHERE jsonb_exists(contributions, 'sex')");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql("UPDATE {$table} SET contributions = (contributions - 'gender') || jsonb_build_object('sex', contributions -> 'gender') WHERE jsonb_exists(contributions, 'gender')");
        }
    }
}
