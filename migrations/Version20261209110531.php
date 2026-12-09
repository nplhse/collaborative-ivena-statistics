<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Makes `public_id` required on `allocation` and `mci_case` (#2354), as on the reference tables since
 * Version20261026215253. Every row got its id from the backfill of the v0.2-beta upgrade, and new rows get one on
 * persist; a row without one has no explore detail page.
 *
 * The migration does not fill missing values: it stops before changing anything and names the number of rows, so
 * that a missed backfill is noticed. The unique indexes already cover the whole column (Version20261127115529).
 *
 * SET NOT NULL reads the whole table under an exclusive lock but does not rewrite it; on `allocation` with about
 * 2.4 million rows this takes seconds.
 */
final class Version20261209110531 extends AbstractMigration
{
    private const array TABLES = ['allocation', 'mci_case'];

    public function getDescription(): string
    {
        return 'Make public_id required on allocation and mci_case.';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $missing = (int) $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE public_id IS NULL', $table));
            $this->abortIf(
                $missing > 0,
                \sprintf('%d row(s) of %s have no public_id. Give them one before migrating (see docs/05-operations/upgrading.md).', $missing, $table),
            );
        }

        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('ALTER TABLE %s ALTER public_id SET NOT NULL', $table));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table) {
            $this->addSql(\sprintf('ALTER TABLE %s ALTER public_id DROP NOT NULL', $table));
        }
    }
}
