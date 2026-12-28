<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;

/**
 * Removes the storage notifications written before #2742. They stored sizes as formatted text; the storage types now
 * store bytes and format them in the reader's locale. Their deliveries go with them (ON DELETE CASCADE), their
 * deduplication keys stay until they expire. The unread counter of each recipient drops by the removed unread entries;
 * the daily clean-up recounts it with the role rules.
 */
final class Version20261217184322 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Delete the storage notifications with formatted sizes (#2742)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            <<<'SQL'
                WITH deleted AS (
                    DELETE FROM notification
                    WHERE type IN ('storage.capacity_alert', 'storage.daily_report')
                    RETURNING recipient_id, read_at IS NULL AND removed_at IS NULL AND in_app_visible AS unread
                ),
                unread AS (
                    SELECT recipient_id, COUNT(*) FILTER (WHERE unread) AS count
                    FROM deleted
                    GROUP BY recipient_id
                )
                UPDATE notification_recipient_state s
                SET unread_count = GREATEST(s.unread_count - unread.count, 0),
                    version = s.version + 1,
                    updated_at = :now
                FROM unread
                WHERE s.user_id = unread.recipient_id
                SQL,
            // In the application's time zone, like the publisher writes it (the database runs in UTC).
            ['now' => new \DateTimeImmutable()->format('Y-m-d H:i:s')],
        );
    }

    public function down(Schema $schema): void
    {
        throw new IrreversibleMigration('Deleted storage notifications cannot be restored.');
    }
}
