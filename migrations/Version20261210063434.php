<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Notifications and reminder dispatches reference the account instead of copying its username or address (#553,
 * ADR 052 section 10).
 *
 * - Notifications about an account get its id as `subjectUserId` and lose the stored `username`, where the id is
 *   known: user registered (`userId`), feedback received (the feedback's submitter) and hospital assignment requested
 *   (the request's requester), and ownership transferred (the request's requester as the new owner, stored as
 *   `newOwner` before; the translations now use `username`). Encounter key changes stored no actor id and keep their
 *   username until the notification retention removes them.
 * - Reminder dispatches get `recipient_id` from the account whose address matches the stored one (case-insensitive);
 *   a dispatch whose address matches no account (changed since, or the account was deleted) keeps no recipient. The
 *   address column is dropped.
 */
final class Version20261210063434 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Reference the account in notifications and reminder dispatches instead of copying username and address (#553, ADR 052)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE notification
            SET parameters = ((parameters::jsonb - 'username') || jsonb_build_object('subjectUserId', ((parameters::jsonb) ->> 'userId')::int))::json
            WHERE type = 'admin.user_registered' AND ((parameters::jsonb) ->> 'userId') ~ '^[0-9]+$'
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE notification n
            SET parameters = ((n.parameters::jsonb - 'username') || jsonb_build_object('subjectUserId', f.submitted_by_id))::json
            FROM feedback f
            WHERE n.type = 'admin.feedback_received'
              AND ((n.parameters::jsonb) ->> 'feedbackId') ~ '^[0-9]+$'
              AND f.id = ((n.parameters::jsonb) ->> 'feedbackId')::int
              AND f.submitted_by_id IS NOT NULL
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE notification n
            SET parameters = ((n.parameters::jsonb - 'username') || jsonb_build_object('subjectUserId', r.requester_id))::json
            FROM hospital_assignment_request r
            WHERE n.type = 'admin.hospital_assignment_requested'
              AND (n.metadata::jsonb) ->> 'reference' = 'hospital_assignment_request:' || r.id
            SQL);

        $this->addSql(<<<'SQL'
            UPDATE notification n
            SET parameters = ((n.parameters::jsonb - 'newOwner') || jsonb_build_object('subjectUserId', r.requester_id))::json
            FROM hospital_assignment_request r
            WHERE n.type = 'hospital_assignment.ownership_transferred'
              AND (n.metadata::jsonb) ->> 'reference' = 'hospital_assignment_request:' || r.id
            SQL);

        $this->addSql('ALTER TABLE monthly_reminder_dispatch ADD recipient_id INT DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE monthly_reminder_dispatch d
            SET recipient_id = u.id
            FROM "user" u
            WHERE d.recipient_email <> '' AND LOWER(u.email) = LOWER(d.recipient_email)
            SQL);
        $this->addSql('ALTER TABLE monthly_reminder_dispatch DROP recipient_email');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE monthly_reminder_dispatch ADD recipient_email VARCHAR(255) DEFAULT '' NOT NULL");
        $this->addSql(<<<'SQL'
            UPDATE monthly_reminder_dispatch d SET recipient_email = u.email FROM "user" u WHERE u.id = d.recipient_id
            SQL);
        $this->addSql('ALTER TABLE monthly_reminder_dispatch DROP recipient_id');
        $this->addSql(<<<'SQL'
            UPDATE notification n
            SET parameters = ((n.parameters::jsonb - 'subjectUserId') || jsonb_build_object(
                CASE WHEN n.type = 'hospital_assignment.ownership_transferred' THEN 'newOwner' ELSE 'username' END, u.username))::json
            FROM "user" u
            WHERE ((n.parameters::jsonb) ->> 'subjectUserId') ~ '^[0-9]+$' AND u.id = ((n.parameters::jsonb) ->> 'subjectUserId')::int
            SQL);
    }
}
