<?php

declare(strict_types=1);

namespace App\Tests\User\Integration\Security\LoginFailure;

use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Application\LoginFailure\LoginFailureIncident;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\Query\LoginFailureIncidentQuery;
use App\User\Infrastructure\Security\LoginFailure\LoginFailureRecorder;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * SQL of the incidents (#2861) on small fixtures. Hashes are readable stand-ins ("id-alice", "ip-1"), except where
 * accounts are matched.
 */
#[CoversClass(LoginFailureIncidentQuery::class)]
final class LoginFailureIncidentQueryTest extends DatabaseKernelTestCase
{
    private LoginFailureIncidentQuery $query;

    private Connection $connection;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->query = self::getContainer()->get(LoginFailureIncidentQuery::class);
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testAnIncidentEndsAfterMoreThanFifteenMinutesWithoutAFailure(): void
    {
        $this->insert('10:00:00', 'failure', 'id-alice', 'ip-1');
        $this->insert('10:15:00', 'failure', 'id-alice', 'ip-1');
        $this->insert('10:30:01', 'failure', 'id-bob', 'ip-2');

        $incidents = $this->query->since(new \DateTimeImmutable('2026-11-26 00:00:00'));

        self::assertSame(
            [['10:30:01', '10:30:01'], ['10:00:00', '10:15:00']],
            array_map(static fn (LoginFailureIncident $incident): array => [$incident->startedAt->format('H:i:s'), $incident->endedAt->format('H:i:s')], $incidents),
        );
    }

    public function testFailuresBeforeTheGivenTimeAreLeftOut(): void
    {
        $this->insert('09:59:59', 'failure', 'id-alice', 'ip-1');
        $this->insert('10:00:00', 'failure', 'id-alice', 'ip-1');

        $incident = $this->onlyIncident('10:00:00');

        self::assertSame(1, $incident->failures);
    }

    public function testCountsKindsAndLooksAtAttemptsOnlyForDistinctValuesAndMaxima(): void
    {
        // Attempts: alice from ip-1 and ip-2, bob refused from ip-1. Threshold and lock are no attempts.
        $this->insert('10:00:00', 'failure', 'id-alice', 'ip-1');
        $this->insert('10:01:00', 'failure', 'id-alice', 'ip-2');
        $this->insert('10:02:00', 'refused', 'id-bob', 'ip-1');
        $this->insert('10:03:00', 'lock_threshold', 'id-carol', null);
        $this->insert('10:04:00', 'account_locked', 'id-dora', null);

        $incident = $this->onlyIncident();

        self::assertSame(
            [2, 1, 1, 1, 2, 2, 2, 2],
            [
                $incident->failures,
                $incident->refused,
                $incident->lockThresholdsReached,
                $incident->accountsLocked,
                $incident->distinctIdentifiers,
                $incident->distinctIps,
                $incident->maxIpsPerIdentifier,
                $incident->maxIdentifiersPerIp,
            ],
        );
    }

    public function testUsernameAndEmailOfAnAccountAreCountedTogetherAndOtherIdentifiersOnlyAsANumber(): void
    {
        $alice = UserFactory::createOne(['username' => 'Alice', 'email' => 'alice@example.org']);
        $bob = UserFactory::createOne(['username' => 'bob', 'email' => 'bob@example.org']);
        UserFactory::createOne(['username' => 'untouched', 'email' => 'untouched@example.org']);
        $this->insert('10:00:00', 'failure', $this->hash('alice'), 'ip-1');
        $this->insert('10:01:00', 'failure', $this->hash('alice@example.org'), 'ip-1');
        $this->insert('10:02:00', 'refused', $this->hash('alice'), 'ip-2');
        $this->insert('10:02:00', 'account_locked', $this->hash('alice'), null);
        $this->insert('10:03:00', 'failure', $this->hash('bob'), 'ip-1');
        $this->insert('10:04:00', 'failure', $this->hash('nobody'), 'ip-1');

        $affected = $this->query->affectedAccounts($this->onlyIncident());

        self::assertSame([
            'accounts' => [
                ['id' => $alice->getId(), 'username' => 'Alice', 'attempts' => 3, 'ips' => 2, 'lockThresholdReached' => false, 'locked' => true],
                ['id' => $bob->getId(), 'username' => 'bob', 'attempts' => 1, 'ips' => 1, 'lockThresholdReached' => false, 'locked' => false],
            ],
            'unknownIdentifiers' => 1,
        ], $affected);
    }

    public function testNumbersTheIpsByAppearanceAndListsTheMostActiveFirst(): void
    {
        $this->insert('10:00:00', 'failure', 'id-alice', 'ip-first');
        $this->insert('10:01:00', 'failure', 'id-alice', 'ip-second');
        $this->insert('10:02:00', 'failure', 'id-bob', 'ip-second');
        $this->insert('10:03:00', 'failure', 'id-alice', 'ip-third');

        $ips = $this->query->topIps($this->onlyIncident(), 2);

        self::assertSame([
            ['number' => 2, 'attempts' => 2, 'identifiers' => 2],
            ['number' => 1, 'attempts' => 1, 'identifiers' => 1],
        ], $ips);
    }

    private function onlyIncident(string $from = '00:00:00'): LoginFailureIncident
    {
        $incidents = $this->query->since(new \DateTimeImmutable('2026-11-26 '.$from));
        self::assertCount(1, $incidents);

        return $incidents[0];
    }

    private function hash(string $identifier): string
    {
        return (string) self::getContainer()->get(LoginFailureRecorder::class)->identifierHash($identifier);
    }

    private function insert(string $time, string $kind, string $identifierHash, ?string $ipHash): void
    {
        $this->connection->insert('login_failure_event', [
            'occurred_at' => '2026-11-26 '.$time,
            'kind' => $kind,
            'identifier_hash' => $identifierHash,
            'ip_hash' => $ipHash,
        ]);
    }
}
