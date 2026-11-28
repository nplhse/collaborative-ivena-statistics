<?php

declare(strict_types=1);

namespace App\Tests\Admin\Integration\Audit;

use App\Admin\Application\Audit\AuditTimelineCursor;
use App\Admin\Application\Audit\AuditTimelineEntry;
use App\Admin\Application\Audit\AuditTimelineFilter;
use App\Admin\Infrastructure\Query\AuditTimelineQuery;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Fixture (ids in insert order, times on 2026-11-13):
 *
 * | # | time     | request | actor | origin    | action | intent            | outcome |
 * |---|----------|---------|-------|-----------|--------|-------------------|---------|
 * | 1 | 09:00:00 | r1      | alice | http      | update | user.admin.updated|         |
 * | 2 | 09:00:00 | r1      | alice | http      | create |                   |         |
 * | 3 | 09:00:00 | r1      | alice | messenger | update | import.run.failed | failed  |
 * | 4 | 10:00:00 | r2      | -     | cli       | create |                   |         |
 * | 5 | 11:00:00 | r3      | bob   | http      | export |                   | success |
 */
#[ResetDatabase]
final class AuditTimelineQueryTest extends KernelTestCase
{
    use Factories;

    /** fixture number => time, as in the table above */
    private const array TIMES = [1 => '09:00:00', 2 => '09:00:00', 3 => '09:00:00', 4 => '10:00:00', 5 => '11:00:00'];

    private Connection $connection;

    private AuditTimelineQuery $query;

    /** @var array<int, int> fixture number => database id */
    private array $ids = [];

    private int $alice;

    private int $bob;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->query = self::getContainer()->get(AuditTimelineQuery::class);

        $this->alice = (int) UserFactory::createOne(['username' => 'alice'])->getId();
        // bob has a display name that sorts before alice (#1240).
        $this->bob = (int) UserFactory::createOne(['username' => 'bob', 'displayName' => 'Aaron Bob'])->getId();
        // Creating the users writes audit entries of its own; the fixture is the only content.
        $this->connection->executeStatement('DELETE FROM audit_log');

        $this->insert(1, '09:00:00', 'r1', $this->alice, 'http', 'update', 'user.admin.updated', null, '{"name":{"old":"a","new":"b"},"email":{"old":"x","new":"y"}}');
        $this->insert(2, '09:00:00', 'r1', $this->alice, 'http', 'create');
        $this->insert(3, '09:00:00', 'r1', $this->alice, 'messenger', 'update', 'import.run.failed', 'failed');
        $this->insert(4, '10:00:00', 'r2', null, 'cli', 'create');
        $this->insert(5, '11:00:00', 'r3', $this->bob, 'http', 'export', null, 'success', '[]');
    }

    public function testTheFirstPageIsNewestFirst(): void
    {
        $page = $this->query->page(new AuditTimelineFilter(), null, 2);

        self::assertSame([5, 4], $this->numbers($page['entries']));
        self::assertTrue($page['hasMore']);
    }

    public function testAPageContinuesAfterTheCursorWithTheHigherIdFirstInTheSameSecond(): void
    {
        $page = $this->query->page(new AuditTimelineFilter(), $this->cursorAt(4), 2);

        self::assertSame([3, 2], $this->numbers($page['entries']));
        self::assertTrue($page['hasMore']);
    }

    public function testTheLastPageHasNoMore(): void
    {
        $page = $this->query->page(new AuditTimelineFilter(), $this->cursorAt(2), 2);

        self::assertSame([1], $this->numbers($page['entries']), 'entry 1 has the same second as the cursor and a lower id');
        self::assertFalse($page['hasMore']);
    }

    public function testEntryCarriesActorAndChangedFieldNamesButNoValues(): void
    {
        $entries = $this->query->page(new AuditTimelineFilter(origin: 'http', action: 'update', requestId: 'r1'), null, 10)['entries'];

        self::assertCount(1, $entries);
        self::assertSame('alice', $entries[0]->actorName);
        self::assertNull($entries[0]->actorDisplayName);
        self::assertSame(['email', 'name'], $entries[0]->changedFields);
        self::assertSame('user.admin.updated', $entries[0]->intent);
        self::assertTrue($entries[0]->legacyRequestId, 'rows without request_id_kind are legacy');
    }

    /**
     * @return iterable<string, array{\Closure(int, int): AuditTimelineFilter, list<int>}>
     */
    public static function filters(): iterable
    {
        yield 'actor' => [static fn (int $alice, int $bob): AuditTimelineFilter => new AuditTimelineFilter(actorId: $alice), [3, 2, 1]];
        yield 'without actor' => [static fn (int $alice, int $bob): AuditTimelineFilter => new AuditTimelineFilter(withoutActor: true), [4]];
        yield 'origin' => [static fn (int $alice, int $bob): AuditTimelineFilter => new AuditTimelineFilter(origin: 'messenger'), [3]];
        yield 'intent' => [static fn (int $alice, int $bob): AuditTimelineFilter => new AuditTimelineFilter(intent: 'user.admin.updated'), [1]];
        yield 'outcome' => [static fn (int $alice, int $bob): AuditTimelineFilter => new AuditTimelineFilter(outcome: 'success'), [5]];
        yield 'object type' => [static fn (int $alice, int $bob): AuditTimelineFilter => new AuditTimelineFilter(entityClass: 'data_export'), [5]];
        yield 'from is inclusive, to exclusive' => [static fn (int $alice, int $bob): AuditTimelineFilter => new AuditTimelineFilter(
            from: new \DateTimeImmutable('2026-11-13 10:00:00'),
            to: new \DateTimeImmutable('2026-11-13 11:00:00'),
        ), [4]];
        yield 'session reference that is no UUID' => [static fn (int $alice, int $bob): AuditTimelineFilter => new AuditTimelineFilter(sessionRef: 'not-a-uuid'), []];
    }

    /**
     * @param \Closure(int, int): AuditTimelineFilter $filter
     * @param list<int>                               $expected
     */
    #[DataProvider('filters')]
    public function testEachFilterNarrowsTheEntries(\Closure $filter, array $expected): void
    {
        $page = $this->query->page($filter($this->alice, $this->bob), null, 10);

        self::assertSame($expected, $this->numbers($page['entries']));
    }

    public function testRequestStatsCountAllEntriesAndMatchingOnesSeparately(): void
    {
        $stats = $this->query->requestStats(['r1', 'r2', 'unknown'], new AuditTimelineFilter(origin: 'http'));

        self::assertSame(['r1', 'r2'], array_keys($stats));
        self::assertSame(3, $stats['r1']->total);
        self::assertSame(2, $stats['r1']->matching);
        self::assertSame(1, $stats['r1']->distinctActors);
        self::assertSame(2, $stats['r1']->distinctOrigins);
        self::assertSame(1, $stats['r2']->total);
        self::assertSame(0, $stats['r2']->matching);
    }

    public function testNoRequestsHaveNoStats(): void
    {
        $stats = $this->query->requestStats([], new AuditTimelineFilter());

        self::assertSame([], $stats);
    }

    /**
     * @return iterable<string, array{string, int, list<int>}>
     */
    public static function requests(): iterable
    {
        yield 'every entry' => ['r1', 10, [1, 2, 3]];
        yield 'up to the limit' => ['r1', 2, [1, 2]];
        yield 'unknown request' => ['unknown', 10, []];
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('requests')]
    public function testARequestListsItsEntriesOldestFirstUpToTheLimit(string $requestId, int $limit, array $expected): void
    {
        $entries = $this->query->request($requestId, $limit);

        self::assertSame($expected, $this->numbers($entries));
    }

    public function testEntryCarriesTheDisplayNameOfTheActor(): void
    {
        $entries = $this->query->page(new AuditTimelineFilter(requestId: 'r3'), null, 10)['entries'];

        self::assertSame('bob', $entries[0]->actorName);
        self::assertSame('Aaron Bob', $entries[0]->actorDisplayName);
    }

    public function testFilterOptionsListDistinctValuesAndActorsByName(): void
    {
        $options = $this->query->filterOptions();

        self::assertSame(['import.run.failed', 'user.admin.updated'], $options->intents);
        self::assertSame(['App\\Example\\Thing', 'data_export'], $options->entityClasses);
        self::assertSame(
            [
                ['id' => $this->bob, 'name' => 'bob', 'displayName' => 'Aaron Bob'],
                ['id' => $this->alice, 'name' => 'alice', 'displayName' => null],
            ],
            $options->actors,
            'sorted by the visible label (display name, else username); entries without actor are offered separately as "none"',
        );
    }

    /**
     * @return iterable<string, array{int, ?string, int, int}>
     */
    public static function newerEntries(): iterable
    {
        yield 'entries 3 (same second, higher id), 4 and 5' => [2, null, 10, 3];
        yield 'counted up to the limit' => [2, null, 2, 2];
        yield 'only matching entries' => [2, 'messenger', 10, 1];
        yield 'nothing after the newest entry' => [5, null, 10, 0];
    }

    #[DataProvider('newerEntries')]
    public function testNewerEntriesAreCountedAfterTheCursorUpToTheLimit(int $since, ?string $origin, int $limit, int $expected): void
    {
        $count = $this->query->countNewer(new AuditTimelineFilter(origin: $origin), $this->cursorAt($since), $limit);

        self::assertSame($expected, $count);
    }

    public function testDetailsReadChangesAndMetadataOfOneEntry(): void
    {
        $this->connection->executeStatement(
            "UPDATE audit_log SET metadata = '{\"intent\":\"user.admin.updated\",\"clientIp\":\"1.2.3.4\"}' WHERE id = :id",
            ['id' => $this->ids[1]],
        );

        $details = $this->query->details($this->ids[1]);

        self::assertNotNull($details);
        self::assertSame($this->ids[1], $details->entry->id);
        self::assertSame(['name', 'email'], array_column($details->changes, 'field'));
        self::assertSame(['intent', 'clientIp'], array_column($details->metadata, 'key'));
    }

    public function testAnUnknownEntryHasNoDetails(): void
    {
        $details = $this->query->details(999_999_999);

        self::assertNull($details);
    }

    private function cursorAt(int $number): AuditTimelineCursor
    {
        return new AuditTimelineCursor(new \DateTimeImmutable('2026-11-13 '.self::TIMES[$number]), $this->ids[$number]);
    }

    /**
     * @param list<AuditTimelineEntry> $entries
     *
     * @return list<int>
     */
    private function numbers(array $entries): array
    {
        $byId = array_flip($this->ids);

        return array_map(static fn (AuditTimelineEntry $e): int => $byId[$e->id], $entries);
    }

    private function insert(
        int $number,
        string $time,
        string $requestId,
        ?int $actorId,
        string $origin,
        string $action,
        ?string $intent = null,
        ?string $outcome = null,
        string $changes = '{}',
    ): void {
        $this->connection->executeStatement(
            'INSERT INTO audit_log (occurred_at, request_id, actor_id, origin, action, entity_class, entity_id, changes, metadata, intent, outcome)
             VALUES (:at, :rid, :actor, :origin, :action, :class, :entityId, :changes, NULL, :intent, :outcome)',
            [
                'at' => '2026-11-13 '.$time,
                'rid' => $requestId,
                'actor' => $actorId,
                'origin' => $origin,
                'action' => $action,
                'class' => 'export' === $action ? 'data_export' : 'App\Example\Thing',
                'entityId' => (string) $number,
                'changes' => $changes,
                'intent' => $intent,
                'outcome' => $outcome,
            ],
        );
        $this->ids[$number] = (int) $this->connection->lastInsertId();
    }
}
