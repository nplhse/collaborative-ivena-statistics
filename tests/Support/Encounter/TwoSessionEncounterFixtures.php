<?php

declare(strict_types=1);

namespace App\Tests\Support\Encounter;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Enum\Sex;
use App\Import\Domain\Entity\Import;
use Cois\Plugin\EdVisit\Domain\Entity\EdVisit;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterTimes;
use Cois\Plugin\EdVisit\Infrastructure\Persistence\EncounterInsertStatement;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Fixture for tests with two database sessions (testing.md, "Tests with two database sessions").
 *
 * DAMA's per-test transaction is invisible to other sessions, so the trait commits a minimal hospital and
 * import through its own connection (plain SQL, no audit rows) and removes them in tearDown(). The competing
 * session is a plain `pgsql` connection, so its statements can be sent without waiting for them. Needs a
 * booted kernel; call commitTwoSessionFixture() in setUp() and removeTwoSessionFixture() in tearDown().
 */
trait TwoSessionEncounterFixtures
{
    /** Own connection of the test; it commits the fixture and plays session 1. */
    private Connection $setup;

    /** @var array{user: int, state: int, dispatch_area: int, hospital: int, import: int}|null */
    private ?array $ids = null;

    private function commitTwoSessionFixture(): void
    {
        $this->setup = DriverManager::getConnection($this->connectionParams());
        $this->ids = $this->setup->transactional(static function (Connection $db): array {
            $now = '2026-11-01 12:00:00';

            $user = (int) $db->fetchOne('INSERT INTO "user" (username, email, roles, password, created_at) VALUES (?, ?, ?, ?, ?) RETURNING id', ['race', 'race@example.test', '[]', 'x', $now]);
            $state = (int) $db->fetchOne('INSERT INTO state (public_id, name, created_at, created_by_id) VALUES (gen_random_uuid(), ?, ?, ?) RETURNING id', ['Race state', $now, $user]);
            $area = (int) $db->fetchOne('INSERT INTO dispatch_area (public_id, name, state_id, created_at, created_by_id) VALUES (gen_random_uuid(), ?, ?, ?, ?) RETURNING id', ['Race area', $state, $now, $user]);
            $hospital = (int) $db->fetchOne(
                'INSERT INTO hospital (public_id, name, location, size, beds, created_at, address_street, address_postal_code, address_city, address_state, address_country, dispatch_area_id, state_id, created_by_id)
                 VALUES (gen_random_uuid(), ?, ?, ?, 100, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
                ['Race hospital', 'Urban', 'Small', $now, 'Street 1', '12345', 'City', 'State', 'DE', $area, $state, $user],
            );
            $import = (int) $db->fetchOne(
                'INSERT INTO import (name, status, type, file_path, file_extension, file_mime_type, file_size, row_count, run_count, run_time, created_at, hospital_id, created_by_id)
                 VALUES (?, ?, ?, ?, ?, ?, 1, 1, 1, 1, ?, ?, ?) RETURNING id',
                ['Race import', 'Completed', 'Closure', 'dummy/path', 'csv', 'text/csv', $now, $hospital, $user],
            );

            return ['user' => $user, 'state' => $state, 'dispatch_area' => $area, 'hospital' => $hospital, 'import' => $import];
        });
    }

    private function removeTwoSessionFixture(): void
    {
        if ($this->setup->isTransactionActive()) {
            $this->setup->rollBack();
        }

        if (null !== $this->ids) {
            $this->setup->executeStatement('DELETE FROM ed_visit WHERE import_id = ?', [$this->ids['import']]);
            $this->setup->executeStatement('DELETE FROM test_visit WHERE import_id = ?', [$this->ids['import']]);
            $this->setup->executeStatement('DELETE FROM encounter WHERE hospital_id = ?', [$this->ids['hospital']]);
            $this->setup->executeStatement('DELETE FROM import WHERE id = ?', [$this->ids['import']]);
            $this->setup->executeStatement('DELETE FROM hospital WHERE id = ?', [$this->ids['hospital']]);
            $this->setup->executeStatement('DELETE FROM dispatch_area WHERE id = ?', [$this->ids['dispatch_area']]);
            $this->setup->executeStatement('DELETE FROM state WHERE id = ?', [$this->ids['state']]);
            $this->setup->executeStatement('DELETE FROM "user" WHERE id = ?', [$this->ids['user']]);
            $this->ids = null;
        }

        $this->setup->close();
    }

    /**
     * @return array{user: int, state: int, dispatch_area: int, hospital: int, import: int}
     */
    private function committed(): array
    {
        self::assertNotNull($this->ids, 'commitTwoSessionFixture() ran in setUp().');

        return $this->ids;
    }

    /**
     * The visit both sessions write: one fingerprint of the committed hospital and import.
     */
    private function raceVisit(): EdVisit
    {
        $em = $this->twoSessionEntityManager();

        return new EdVisit(
            hospital: $em->getReference(Hospital::class, $this->committed()['hospital']),
            import: $em->getReference(Import::class, $this->committed()['import']),
            keyGeneration: 1,
            visitFingerprint: hash('sha256', 'visit|race'),
            caseKey: hash('sha256', 'case|race'),
            age: 70,
            sex: Sex::Male,
            times: new EncounterTimes(edAdmissionAt: new \DateTimeImmutable('2026-10-12 23:58')),
        );
    }

    private function pgsqlConnection(): \PgSql\Connection
    {
        $params = $this->connectionParams();
        $dsn = sprintf(
            "host='%s' port='%s' dbname='%s' user='%s' password='%s'",
            (string) ($params['host'] ?? '127.0.0.1'),
            (string) ($params['port'] ?? 5432),
            (string) ($params['dbname'] ?? ''),
            (string) ($params['user'] ?? ''),
            (string) ($params['password'] ?? ''),
        );
        $connection = pg_connect($dsn, \PGSQL_CONNECT_FORCE_NEW);
        self::assertInstanceOf(\PgSql\Connection::class, $connection);

        return $connection;
    }

    /**
     * Sends the statement on the pgsql session without waiting for its result.
     */
    private function sendWithoutWaiting(\PgSql\Connection $session, EncounterInsertStatement $statement): void
    {
        self::assertTrue(pg_send_query_params($session, $this->numberedPlaceholders($statement->sql), $this->databaseValues($statement)));
    }

    private function runOn(\PgSql\Connection $session, EncounterInsertStatement $statement): \PgSql\Result
    {
        $result = pg_query_params($session, $this->numberedPlaceholders($statement->sql), $this->databaseValues($statement));
        self::assertInstanceOf(\PgSql\Result::class, $result);

        return $result;
    }

    /**
     * Waits until the backend $pid waits for a lock, polled through a connection of its own: inside a transaction
     * PostgreSQL keeps showing the pg_stat_activity snapshot of its first read.
     */
    private function waitUntilBackendWaitsForALock(int $pid, string $failure): void
    {
        $observer = DriverManager::getConnection($this->connectionParams());

        try {
            $this->waitUntil(
                static fn (): bool => false !== $observer->fetchOne("SELECT 1 FROM pg_stat_activity WHERE pid = ? AND wait_event_type = 'Lock'", [$pid]),
                5,
                $failure,
            );
        } finally {
            $observer->close();
        }
    }

    /**
     * Polls $condition every 10 ms until it holds; fails with $failure after $timeoutSeconds.
     *
     * @param \Closure(): bool $condition
     */
    private function waitUntil(\Closure $condition, int $timeoutSeconds, string $failure): void
    {
        $deadline = hrtime(true) + $timeoutSeconds * 1_000_000_000;
        while (hrtime(true) < $deadline) {
            if ($condition()) {
                return;
            }
            usleep(10_000);
        }

        self::fail(sprintf('%s (waited %d s)', $failure, $timeoutSeconds));
    }

    private function numberedPlaceholders(string $sql): string
    {
        $position = 0;

        return (string) preg_replace_callback('/\?/', static function () use (&$position): string {
            return '$'.++$position;
        }, $sql);
    }

    /**
     * @return list<string|null>
     */
    private function databaseValues(EncounterInsertStatement $statement): array
    {
        $platform = $this->setup->getDatabasePlatform();
        $values = [];
        foreach ($statement->params as $i => $value) {
            $converted = $statement->types[$i]->convertToDatabaseValue($value, $platform);
            $values[] = match (true) {
                null === $converted => null,
                \is_bool($converted) => $converted ? 't' : 'f',
                \is_scalar($converted) => (string) $converted,
                default => throw new \LogicException('Unexpected database value for parameter '.$i.'.'),
            };
        }

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private function connectionParams(): array
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $params = $connection->getParams();
        unset($params['dama.connection_key'], $params['dbname_suffix'], $params['idle_connection_ttl']);

        return $params;
    }

    private function twoSessionEntityManager(): EntityManagerInterface
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }
}
