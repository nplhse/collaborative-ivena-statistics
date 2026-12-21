<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Query;

use App\User\Application\LoginFailure\LoginFailureIncident;
use App\User\Domain\Enum\LoginFailureKind;
use App\User\Infrastructure\Security\LoginFailure\LoginFailureRecorder;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Groups the single failures of `login_failure_event` into incidents for the admin view (#2861).
 *
 * Every row between the first and the last row of an incident belongs to it, so the details of an incident are read by
 * its time range.
 */
final readonly class LoginFailureIncidentQuery
{
    private const array ATTEMPTS = [LoginFailureKind::Failure->value, LoginFailureKind::Refused->value];

    public function __construct(
        private Connection $connection,
        private LoginFailureRecorder $recorder,
    ) {
    }

    /** @return list<LoginFailureIncident> newest first */
    public function since(\DateTimeImmutable $from): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                WITH marked AS (
                    SELECT id, occurred_at, kind, identifier_hash, ip_hash,
                           CASE WHEN occurred_at - LAG(occurred_at) OVER (ORDER BY occurred_at, id) <= make_interval(mins => :gap)
                                THEN 0 ELSE 1 END AS is_start
                    FROM login_failure_event
                    WHERE occurred_at >= :from
                ), numbered AS (
                    SELECT *, SUM(is_start) OVER (ORDER BY occurred_at, id) AS incident
                    FROM marked
                ), per_identifier AS (
                    SELECT incident, MAX(n) AS max_ips
                    FROM (
                        SELECT incident, COUNT(DISTINCT ip_hash) AS n
                        FROM numbered
                        WHERE kind IN (:attempts) AND identifier_hash IS NOT NULL
                        GROUP BY incident, identifier_hash
                    ) counted
                    GROUP BY incident
                ), per_ip AS (
                    SELECT incident, MAX(n) AS max_identifiers
                    FROM (
                        SELECT incident, COUNT(DISTINCT identifier_hash) AS n
                        FROM numbered
                        WHERE kind IN (:attempts) AND ip_hash IS NOT NULL
                        GROUP BY incident, ip_hash
                    ) counted
                    GROUP BY incident
                )
                SELECT MIN(e.id) AS id,
                       MIN(e.occurred_at) AS started_at,
                       MAX(e.occurred_at) AS ended_at,
                       COUNT(*) FILTER (WHERE e.kind = :failure) AS failures,
                       COUNT(*) FILTER (WHERE e.kind = :refused) AS refused,
                       COUNT(*) FILTER (WHERE e.kind = :lock_threshold) AS lock_thresholds,
                       COUNT(*) FILTER (WHERE e.kind = :account_locked) AS locks,
                       COUNT(DISTINCT e.identifier_hash) FILTER (WHERE e.kind IN (:attempts)) AS distinct_identifiers,
                       COUNT(DISTINCT e.ip_hash) FILTER (WHERE e.kind IN (:attempts)) AS distinct_ips,
                       COALESCE(MAX(per_identifier.max_ips), 0) AS max_ips,
                       COALESCE(MAX(per_ip.max_identifiers), 0) AS max_identifiers
                FROM numbered e
                LEFT JOIN per_identifier ON per_identifier.incident = e.incident
                LEFT JOIN per_ip ON per_ip.incident = e.incident
                GROUP BY e.incident
                ORDER BY started_at DESC, id DESC
                SQL,
            [
                'from' => $from->format('Y-m-d H:i:s'),
                'gap' => LoginFailureIncident::GAP_MINUTES,
                'attempts' => self::ATTEMPTS,
                'failure' => LoginFailureKind::Failure->value,
                'refused' => LoginFailureKind::Refused->value,
                'lock_threshold' => LoginFailureKind::LockThresholdReached->value,
                'account_locked' => LoginFailureKind::AccountLocked->value,
            ],
            ['attempts' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): LoginFailureIncident => new LoginFailureIncident(
            id: (int) $row['id'],
            startedAt: new \DateTimeImmutable((string) $row['started_at']),
            endedAt: new \DateTimeImmutable((string) $row['ended_at']),
            failures: (int) $row['failures'],
            refused: (int) $row['refused'],
            lockThresholdsReached: (int) $row['lock_thresholds'],
            accountsLocked: (int) $row['locks'],
            distinctIdentifiers: (int) $row['distinct_identifiers'],
            distinctIps: (int) $row['distinct_ips'],
            maxIpsPerIdentifier: (int) $row['max_ips'],
            maxIdentifiersPerIp: (int) $row['max_identifiers'],
        ), $rows);
    }

    /**
     * Existing accounts whose current username or email was tried, most attempts first. The hashes cannot be read back,
     * so the hashes of all accounts are computed and compared.
     *
     * @return array{accounts: list<array{id: int, username: string, attempts: int, ips: int, lockThresholdReached: bool, locked: bool}>, unknownIdentifiers: int}
     */
    public function affectedAccounts(LoginFailureIncident $incident): array
    {
        $users = [];
        $userIdByHash = [];
        foreach ($this->connection->fetchAllAssociative('SELECT id, username, email FROM "user" ORDER BY id') as $user) {
            $id = (int) $user['id'];
            $users[$id] = (string) $user['username'];
            foreach ([$user['username'], $user['email']] as $identifier) {
                $hash = $this->recorder->identifierHash((string) $identifier);
                if (null !== $hash) {
                    $userIdByHash[$hash] = $id;
                }
            }
        }

        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT identifier_hash, ip_hash,
                       COUNT(*) FILTER (WHERE kind IN (:attempts)) AS attempts,
                       COUNT(*) FILTER (WHERE kind = :lock_threshold) AS lock_thresholds,
                       COUNT(*) FILTER (WHERE kind = :account_locked) AS locks
                FROM login_failure_event
                WHERE occurred_at BETWEEN :start AND :end AND identifier_hash IS NOT NULL
                GROUP BY identifier_hash, ip_hash
                SQL,
            [
                ...$this->range($incident),
                'attempts' => self::ATTEMPTS,
                'lock_threshold' => LoginFailureKind::LockThresholdReached->value,
                'account_locked' => LoginFailureKind::AccountLocked->value,
            ],
            ['attempts' => ArrayParameterType::STRING],
        );

        $accounts = [];
        $ips = [];
        $unknown = [];
        foreach ($rows as $row) {
            $hash = (string) $row['identifier_hash'];
            $id = $userIdByHash[$hash] ?? null;
            if (null === $id) {
                $unknown[$hash] = true;
                continue;
            }

            $accounts[$id] ??= ['id' => $id, 'username' => $users[$id], 'attempts' => 0, 'ips' => 0, 'lockThresholdReached' => false, 'locked' => false];
            $accounts[$id]['attempts'] += (int) $row['attempts'];
            $accounts[$id]['lockThresholdReached'] = $accounts[$id]['lockThresholdReached'] || (int) $row['lock_thresholds'] > 0;
            $accounts[$id]['locked'] = $accounts[$id]['locked'] || (int) $row['locks'] > 0;
            if (null !== $row['ip_hash']) {
                // Username and email of one account can be tried from the same IP.
                $ips[$id][(string) $row['ip_hash']] = true;
                $accounts[$id]['ips'] = \count($ips[$id]);
            }
        }

        usort($accounts, static fn (array $a, array $b): int => [$b['attempts'], $a['username']] <=> [$a['attempts'], $b['username']]);

        return ['accounts' => $accounts, 'unknownIdentifiers' => \count($unknown)];
    }

    /**
     * IPs of an incident without their hash: numbered in the order in which they appeared, most attempts first.
     *
     * @return list<array{number: int, attempts: int, identifiers: int}>
     */
    public function topIps(LoginFailureIncident $incident, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT ROW_NUMBER() OVER (ORDER BY MIN(occurred_at), MIN(id)) AS number,
                       COUNT(*) AS attempts,
                       COUNT(DISTINCT identifier_hash) AS identifiers
                FROM login_failure_event
                WHERE occurred_at BETWEEN :start AND :end AND kind IN (:attempts) AND ip_hash IS NOT NULL
                GROUP BY ip_hash
                ORDER BY attempts DESC, number
                LIMIT :limit
                SQL,
            [...$this->range($incident), 'attempts' => self::ATTEMPTS, 'limit' => $limit],
            ['attempts' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): array => [
            'number' => (int) $row['number'],
            'attempts' => (int) $row['attempts'],
            'identifiers' => (int) $row['identifiers'],
        ], $rows);
    }

    /** @return array{start: string, end: string} */
    private function range(LoginFailureIncident $incident): array
    {
        return [
            'start' => $incident->startedAt->format('Y-m-d H:i:s'),
            'end' => $incident->endedAt->format('Y-m-d H:i:s'),
        ];
    }
}
