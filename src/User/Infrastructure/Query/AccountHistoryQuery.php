<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Query;

use Doctrine\DBAL\Connection;

/**
 * The history of an account (ADR 052, section 7): every row of another table that refers to it, except the account's
 * own settings and personal state, which a hard delete may take with it. An account with history is removed by
 * pseudonymisation, never by a hard delete.
 *
 * The references are read from the foreign keys of the database, so a new table that refers to `user` counts as
 * history until it is listed in PERSONAL_STATE. Copies of the id outside foreign keys are added explicitly.
 */
final readonly class AccountHistoryQuery
{
    /**
     * `table.column` of rows that only describe the account itself; the hard delete removes them with the account
     * (their foreign keys cascade). Everything else is history.
     */
    public const array PERSONAL_STATE = [
        'cookie_consent.user_id',
        'data_table_preference.user_id',
        'help_feedback.user_id',
        'notification.recipient_id',
        'notification_deduplication.recipient_id',
        'notification_recipient_state.user_id',
        'reaction.user_id',
        'reset_password_request.user_id',
        'saved_explorer_view_favorite.user_id',
        'user_activity.user_id',
        'user_import_milestone.user_id',
        'user_notification_preference.user_id',
        'user_onboarding_step.user_id',
        'user_whats_new_dismissal.user_id',
        'user_whats_new_item_click.user_id',
    ];

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return array<string, int> number of rows per `table.column` that refer to the account; empty without history
     */
    public function references(int $userId): array
    {
        $references = [];
        foreach ($this->foreignKeysToUser() as ['table' => $table, 'column' => $column]) {
            $reference = $table.'.'.$column;
            if (\in_array($reference, self::PERSONAL_STATE, true)) {
                continue;
            }

            $count = (int) $this->connection->fetchOne(\sprintf(
                'SELECT COUNT(*) FROM %s WHERE %s = :user',
                $this->connection->quoteSingleIdentifier($table),
                $this->connection->quoteSingleIdentifier($column),
            ), ['user' => $userId]);
            if ($count > 0) {
                $references[$reference] = $count;
            }
        }

        // The acceptance of the terms of use is personal state, the upload authority for a hospital is history.
        unset($references['terms_acceptance.user_id']);
        $uploadAuthorities = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM terms_acceptance WHERE user_id = :user AND hospital_id IS NOT NULL',
            ['user' => $userId],
        );
        if ($uploadAuthorities > 0) {
            $references['terms_acceptance.user_id'] = $uploadAuthorities;
        }

        // Batch runs keep their initiator as an id in JSON, without a foreign key.
        $batchRuns = (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM import_batch_run WHERE (options::jsonb) ->> 'initiatedByUserId' = :user",
            ['user' => (string) $userId],
        );
        if ($batchRuns > 0) {
            $references['import_batch_run.options'] = $batchRuns;
        }

        // Reminder dispatches keep their recipient as an id without a foreign key (Engagement does not depend on User).
        $dispatches = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM monthly_reminder_dispatch WHERE recipient_id = :user',
            ['user' => $userId],
        );
        if ($dispatches > 0) {
            $references['monthly_reminder_dispatch.recipient_id'] = $dispatches;
        }

        ksort($references);

        return $references;
    }

    /**
     * @return list<array{table: string, column: string}> every foreign key column that refers to `user`
     */
    private function foreignKeysToUser(): array
    {
        /** @var list<array{table: string, column: string}> $references */
        $references = $this->connection->fetchAllAssociative(
            "SELECT DISTINCT t.relname AS table, a.attname AS column
             FROM pg_constraint c
             JOIN pg_class t ON t.oid = c.conrelid
             JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)
             WHERE c.contype = 'f' AND c.confrelid = '\"user\"'::regclass
             ORDER BY 1, 2",
        );

        return $references;
    }
}
