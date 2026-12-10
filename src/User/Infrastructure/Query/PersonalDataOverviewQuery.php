<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Query;

use App\User\Application\PersonalData\PersonalDataCatalog;
use App\User\Application\PersonalData\PersonalDataCategory;
use Doctrine\DBAL\Connection;

/**
 * The personal data overview of one account (#1576, GDPR Art. 15): per category of PersonalDataCatalog the values of
 * the account and the number of records that refer to it. Secrets are read only as "set" or a count.
 */
final readonly class PersonalDataOverviewQuery
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Connection $connection,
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
            $categories[] = new PersonalDataCategory($key, $treatment, $values[$key] ?? [], $records[$key] ?? 0);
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
                'encounter_access' => $this->hospitalNames('SELECT h.name FROM encounter_access_grant g JOIN hospital h ON h.id = g.hospital_id WHERE g.user_id = :id ORDER BY h.name', $userId),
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
     * Rows per category that refer to the account, over every foreign key in PersonalDataCatalog::REFERENCES.
     *
     * @return array<string, int>
     */
    private function records(int $userId): array
    {
        $parts = [];
        foreach (PersonalDataCatalog::REFERENCES as $reference => $category) {
            [$table, $column] = explode('.', $reference, 2) + [1 => ''];
            $parts[] = \sprintf(
                'SELECT %s AS category, COUNT(*) AS records FROM %s WHERE %s = :id',
                $this->connection->quote($category),
                $this->connection->quoteSingleIdentifier($table),
                $this->connection->quoteSingleIdentifier($column),
            );
        }

        /** @var list<array{category: string, records: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT category, SUM(records) AS records FROM ('.implode(' UNION ALL ', $parts).') r GROUP BY category',
            ['id' => $userId],
        );

        $records = [];
        foreach ($rows as $row) {
            $records[$row['category']] = (int) $row['records'];
        }

        return $records;
    }
}
