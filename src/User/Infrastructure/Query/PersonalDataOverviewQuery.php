<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Query;

use App\User\Application\PersonalData\PersonalDataCatalog;
use App\User\Application\PersonalData\PersonalDataCategory;
use App\User\Application\PersonalData\PersonalDataReferences;
use Doctrine\DBAL\Connection;

/**
 * The personal data overview of one account (#1576, GDPR Art. 15): per category of PersonalDataCatalog the values of
 * the account and the number of records that refer to it. Secrets are read only as "set" or a count.
 */
final readonly class PersonalDataOverviewQuery
{
    /** Stands for the application where records are counted per plugin key. */
    private const string APPLICATION = '';

    public function __construct(
        private Connection $connection,
        private PersonalDataReferences $references,
    ) {
    }

    /**
     * @return list<PersonalDataCategory>
     */
    public function forAccount(int $userId): array
    {
        $values = $this->values($userId);
        $records = $this->records($userId);

        $categories = [];
        foreach (PersonalDataCatalog::CATEGORIES as $key => $treatment) {
            $categoryRecords = [];
            $pluginRecords = [];
            foreach (PersonalDataCatalog::TYPES as $type => $category) {
                if ($category !== $key || !isset($records[$type])) {
                    continue;
                }
                $categoryRecords[$type] = array_sum($records[$type]);
                foreach ($records[$type] as $plugin => $count) {
                    if (self::APPLICATION !== $plugin) {
                        $pluginRecords[$plugin][$type] = $count;
                    }
                }
            }

            $categories[] = new PersonalDataCategory($key, $treatment, $values[$key] ?? [], $categoryRecords, $pluginRecords);
        }

        return $categories;
    }

    /**
     * @return array<string, array<string, scalar|\DateTimeImmutable|list<string>|list<array<string, scalar|null>>|null>>
     */
    private function values(int $userId): array
    {
        /** @var array{username: string, email: string, display_name: string|null, locale: string|null, is_verified: bool, created_at: string, roles: string, login_link_enabled: bool, totp_enabled_at: string|null, backup_codes: int|null, receives_monthly_submission_reminder: bool}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT username, email, display_name, locale, is_verified, created_at, roles, login_link_enabled, totp_enabled_at,
                    json_array_length(backup_code_hashes::json) AS backup_codes, receives_monthly_submission_reminder
             FROM "user" WHERE id = :id',
            ['id' => $userId],
        );
        if (false === $row) {
            return [];
        }

        /** @var list<string> $roles */
        $roles = json_decode($row['roles'], true, flags: \JSON_THROW_ON_ERROR);
        $roles = array_values(array_unique([...$roles, 'ROLE_USER']));
        sort($roles);

        return [
            'account' => [
                'account_number' => $userId,
                'username' => $row['username'],
                'email' => $row['email'],
                'display_name' => $row['display_name'],
                'locale' => $row['locale'],
                'verified' => $row['is_verified'],
                'registered_at' => new \DateTimeImmutable($row['created_at']),
            ],
            'sign_in' => [
                'login_link' => $row['login_link_enabled'],
                'two_factor' => null !== $row['totp_enabled_at'],
                'two_factor_since' => null !== $row['totp_enabled_at'] ? new \DateTimeImmutable($row['totp_enabled_at']) : null,
                'backup_codes_left' => null !== $row['totp_enabled_at'] ? (int) $row['backup_codes'] : null,
            ],
            'access' => [
                'roles' => $roles,
                'responsible_for' => $this->hospitalNames('SELECT name FROM hospital WHERE owner_id = :id ORDER BY name', $userId),
                'hospital_access' => $this->hospitalNames('SELECT h.name FROM hospital_access_grant g JOIN hospital h ON h.id = g.hospital_id WHERE g.user_id = :id ORDER BY h.name', $userId),
                // A grant for one plugin names its plugin key (#2900); a grant for all plugins the hospital alone.
                'encounter_access' => $this->hospitalNames("SELECT h.name || COALESCE(' (' || g.plugin_key || ')', '') FROM encounter_access_grant g JOIN hospital h ON h.id = g.hospital_id WHERE g.user_id = :id ORDER BY h.name, g.plugin_key NULLS FIRST", $userId),
            ],
            'consents' => [
                'terms' => $this->termsAcceptances($userId),
            ],
            'settings' => [
                'monthly_reminder' => $row['receives_monthly_submission_reminder'],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    private function hospitalNames(string $sql, int $userId): array
    {
        /** @var list<string> $names */
        $names = $this->connection->fetchFirstColumn($sql, ['id' => $userId]);

        return $names;
    }

    /**
     * @return list<array{kind: string, version: string, accepted_at: string, hospital: string|null}>
     */
    private function termsAcceptances(int $userId): array
    {
        /** @var list<array{kind: string, version: string, accepted_at: string, hospital: string|null}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT t.kind, t.terms_version AS version, t.accepted_at, h.name AS hospital
             FROM terms_acceptance t LEFT JOIN hospital h ON h.id = t.hospital_id
             WHERE t.user_id = :id ORDER BY t.accepted_at, t.id',
            ['id' => $userId],
        );

        return $rows;
    }

    /**
     * Rows per kind of record that refer to the account, over every foreign key in PersonalDataReferences (core and
     * plugins). A row that refers to the account through several columns of the same kind (created and changed by)
     * counts once.
     *
     * @return array<string, array<string, int>> kind of record => plugin key or APPLICATION => number above zero
     */
    private function records(int $userId): array
    {
        $columns = [];
        foreach ($this->references->all() as $reference => $type) {
            [$table, $column] = explode('.', $reference, 2) + [1 => ''];
            $columns[$type][$table][] = $column;
        }

        $plugins = $this->references->pluginTables();
        $parts = [];
        foreach ($columns as $type => $tables) {
            foreach ($tables as $table => $tableColumns) {
                $parts[] = \sprintf(
                    'SELECT %s AS type, %s AS plugin, COUNT(*) AS records FROM %s WHERE %s',
                    $this->connection->quote($type),
                    $this->connection->quote($plugins[$table] ?? self::APPLICATION),
                    $this->connection->quoteSingleIdentifier($table),
                    implode(' OR ', array_map(fn (string $column): string => $this->connection->quoteSingleIdentifier($column).' = :id', $tableColumns)),
                );
            }
        }

        /** @var list<array{type: string, plugin: string, records: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT type, plugin, SUM(records) AS records FROM ('.implode(' UNION ALL ', $parts).') r GROUP BY type, plugin HAVING SUM(records) > 0 ORDER BY type, plugin',
            ['id' => $userId],
        );

        $records = [];
        foreach ($rows as $row) {
            $records[$row['type']][$row['plugin']] = (int) $row['records'];
        }

        return $records;
    }

    /**
     * Texts the person wrote, for the JSON copy (#1576, GDPR Art. 15): blog comments, comments on data extract requests,
     * feedback messages and the texts of hospital assignment requests. Texts of other people are not included.
     *
     * @return array{blog_comments: list<array{text: string, written_at: string, post_title: string|null, post_slug: string|null, redacted: bool}>, data_request_comments: list<array{text: string, written_at: string, request: string, redacted: bool}>, feedback: list<array{text: string, written_at: string}>, assignment_requests: list<array{hospital: string|null, reason: string|null, explanation: string|null, comment: string|null, status: string, written_at: string}>}
     */
    public function ownTexts(int $userId): array
    {
        /** @var list<array{text: string, written_at: string, post_title: string|null, post_slug: string|null, redacted: bool}> $blogComments */
        $blogComments = $this->connection->fetchAllAssociative(
            'SELECT c.content AS text, c.created_at AS written_at, p.title AS post_title, p.slug AS post_slug, c.redacted_at IS NOT NULL AS redacted
             FROM post_comment c LEFT JOIN post p ON p.id = c.post_id WHERE c.author_id = :id ORDER BY c.created_at, c.id',
            ['id' => $userId],
        );
        /** @var list<array{text: string, written_at: string, request: string, redacted: bool}> $requestComments */
        $requestComments = $this->connection->fetchAllAssociative(
            'SELECT c.body AS text, c.created_at AS written_at, r.public_id::text AS request, c.redacted_at IS NOT NULL AS redacted
             FROM data_request_comment c JOIN data_request r ON r.id = c.request_id WHERE c.author_id = :id ORDER BY c.created_at, c.id',
            ['id' => $userId],
        );
        /** @var list<array{text: string, written_at: string}> $feedback */
        $feedback = $this->connection->fetchAllAssociative(
            'SELECT message AS text, created_at AS written_at FROM feedback WHERE submitted_by_id = :id ORDER BY created_at, id',
            ['id' => $userId],
        );
        /** @var list<array{hospital: string|null, reason: string|null, explanation: string|null, comment: string|null, status: string, written_at: string}> $assignmentRequests */
        $assignmentRequests = $this->connection->fetchAllAssociative(
            'SELECT COALESCE(h.name, a.requested_hospital_name) AS hospital, a.reason, a.explanation, a.comment, a.status, a.created_at AS written_at
             FROM hospital_assignment_request a LEFT JOIN hospital h ON h.id = a.hospital_id WHERE a.requester_id = :id ORDER BY a.created_at, a.id',
            ['id' => $userId],
        );

        return [
            'blog_comments' => $blogComments,
            'data_request_comments' => $requestComments,
            'feedback' => $feedback,
            'assignment_requests' => $assignmentRequests,
        ];
    }
}
