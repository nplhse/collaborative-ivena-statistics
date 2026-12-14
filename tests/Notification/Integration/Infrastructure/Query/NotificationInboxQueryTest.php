<?php

declare(strict_types=1);

namespace App\Tests\Notification\Integration\Infrastructure\Query;

use App\Notification\Application\Contract\NotificationInboxQueryInterface;
use App\Notification\Application\Inbox\InboxCursor;
use App\Notification\Application\Inbox\InboxEntry;
use App\Notification\Application\Inbox\InboxPage;
use App\Notification\Domain\Enum\NotificationAccessScope;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Notification\Infrastructure\Factory\NotificationRecipientStateFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Notification\NotificationTestState;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;

final class NotificationInboxQueryTest extends DatabaseKernelTestCase
{
    private NotificationInboxQueryInterface $query;

    private NotificationTestState $testState;

    protected function setUp(): void
    {
        $this->query = self::getContainer()->get(NotificationInboxQueryInterface::class);
        $this->testState = new NotificationTestState(self::getContainer()->get(Connection::class));
    }

    public function testStateIsEmptyWithoutStoredState(): void
    {
        $state = $this->query->state((int) UserFactory::createOne()->getId());

        self::assertSame([0, 0], [$state->version, $state->unreadCount]);
    }

    public function testStateReadsTheStoredValues(): void
    {
        $user = UserFactory::createOne();
        NotificationRecipientStateFactory::createOne(['user' => $user, 'version' => 7, 'unreadCount' => 3]);

        $state = $this->query->state((int) $user->getId());

        self::assertSame([7, 3], [$state->version, $state->unreadCount]);
    }

    public function testLatestUnreadReturnsTheNewestOwnEntriesUpToTheLimit(): void
    {
        $user = UserFactory::createOne();
        $this->entry($user, '2026-10-01 10:00:00');
        $second = $this->entry($user, '2026-10-02 10:00:00');
        $third = $this->entry($user, '2026-10-03 10:00:00');

        $latest = $this->query->latestUnread((int) $user->getId(), 2);

        self::assertSame([$third, $second], $this->ids($latest));
    }

    public function testLatestUnreadLeavesOutReadRemovedEmailOnlyAndForeignEntries(): void
    {
        $user = UserFactory::createOne();
        $unread = $this->entry($user, '2026-10-01 10:00:00');
        $this->testState->markRead(NotificationFactory::createOne(['recipient' => $user, 'createdAt' => new \DateTimeImmutable('2026-10-09 10:00:00')]), new \DateTimeImmutable('2026-10-09 11:00:00'));
        $this->testState->markRemoved(NotificationFactory::createOne(['recipient' => $user, 'createdAt' => new \DateTimeImmutable('2026-10-09 10:00:00')]), new \DateTimeImmutable('2026-10-09 11:00:00'));
        NotificationFactory::createOne(['recipient' => $user, 'inAppVisible' => false, 'createdAt' => new \DateTimeImmutable('2026-10-09 10:00:00')]);
        NotificationFactory::createOne(['createdAt' => new \DateTimeImmutable('2026-10-09 10:00:00')]);

        $latest = $this->query->latestUnread((int) $user->getId());

        self::assertSame([$unread], $this->ids($latest));
    }

    public function testCountIncludesReadEntriesAndLeavesOutRemovedEmailOnlyAndForeignOnes(): void
    {
        $user = UserFactory::createOne();
        $this->entry($user, '2026-10-01 10:00:00');
        $this->testState->markRead(NotificationFactory::createOne(['recipient' => $user]), new \DateTimeImmutable('2026-10-03 10:00:00'));
        $this->testState->markRemoved(NotificationFactory::createOne(['recipient' => $user]), new \DateTimeImmutable('2026-10-03 10:00:00'));
        NotificationFactory::createOne(['recipient' => $user, 'inAppVisible' => false]);
        NotificationFactory::createOne();

        $count = $this->query->count((int) $user->getId());

        self::assertSame(2, $count);
    }

    public function testCountWithoutEntriesIsZero(): void
    {
        $count = $this->query->count((int) UserFactory::createOne()->getId());

        self::assertSame(0, $count);
    }

    /**
     * Five entries at the same time are ordered by id, newest first: pages of two hold [5, 4], [3, 2], [1].
     */
    public function testTheFirstPageHasNothingNewer(): void
    {
        [$user, $ids] = $this->fiveEntriesAtTheSameTime();

        $first = $this->query->page($this->id($user), size: 2);

        self::assertSame([$ids[4], $ids[3]], $this->ids($first->entries));
        self::assertInstanceOf(InboxCursor::class, $first->olderCursor);
        self::assertNull($first->newerCursor);
    }

    public function testTheOlderCursorLeadsToTheNextPage(): void
    {
        [$user, $ids] = $this->fiveEntriesAtTheSameTime();
        $first = $this->query->page($this->id($user), size: 2);

        $second = $this->query->page($this->id($user), before: $first->olderCursor, size: 2);

        self::assertSame([$ids[2], $ids[1]], $this->ids($second->entries));
        self::assertInstanceOf(InboxCursor::class, $second->newerCursor);
    }

    public function testTheLastPageHasNothingOlder(): void
    {
        [$user, $ids] = $this->fiveEntriesAtTheSameTime();

        $last = $this->query->page($this->id($user), before: $this->cursorAt($ids[1]), size: 2);

        self::assertSame([$ids[0]], $this->ids($last->entries));
        self::assertNull($last->olderCursor);
    }

    public function testTheNewerCursorLeadsBackNewestFirst(): void
    {
        [$user, $ids] = $this->fiveEntriesAtTheSameTime();

        $back = $this->query->page($this->id($user), after: $this->cursorAt($ids[0]), size: 2);

        self::assertSame([$ids[2], $ids[1]], $this->ids($back->entries));
        self::assertInstanceOf(InboxCursor::class, $back->olderCursor);
    }

    public function testGoingBackToTheNewestEntriesHasNothingNewer(): void
    {
        [$user, $ids] = $this->fiveEntriesAtTheSameTime();

        $back = $this->query->page($this->id($user), after: $this->cursorAt($ids[2]), size: 2);

        self::assertSame([$ids[4], $ids[3]], $this->ids($back->entries));
        self::assertNull($back->newerCursor);
    }

    public function testBeforeWinsOverAfter(): void
    {
        [$user, $ids] = $this->fiveEntriesAtTheSameTime();

        $page = $this->query->page($this->id($user), before: $this->cursorAt($ids[1]), after: $this->cursorAt($ids[3]), size: 2);

        self::assertSame([$ids[0]], $this->ids($page->entries));
    }

    public function testAPageBeyondTheOldestEntryIsEmpty(): void
    {
        $user = UserFactory::createOne();
        $oldest = $this->entry($user, '2026-10-10 10:00:00');

        $page = $this->query->page($this->id($user), before: $this->cursorAt($oldest));

        self::assertSame([[], null, null], [$page->entries, $page->olderCursor, $page->newerCursor]);
    }

    public function testAPageBeyondTheNewestEntryIsEmpty(): void
    {
        $user = UserFactory::createOne();
        $newest = $this->entry($user, '2026-10-10 10:00:00');

        $page = $this->query->page($this->id($user), after: $this->cursorAt($newest));

        self::assertSame([], $page->entries);
    }

    /**
     * Entries at 10, 11, 12, 13 and 14 o'clock; the ones at 11 and 13 are read.
     */
    public function testAnUnreadPageLeavesOutReadEntries(): void
    {
        [$user, $unread] = $this->entriesEveryOtherOneRead();

        $first = $this->query->page($this->id($user), size: 2, unreadOnly: true);

        self::assertSame([$unread[2], $unread[1]], $this->ids($first->entries));
    }

    public function testTheNextUnreadPageEndsWithTheOldestUnreadEntry(): void
    {
        [$user, $unread] = $this->entriesEveryOtherOneRead();

        $second = $this->query->page($this->id($user), before: $this->cursorAt($unread[1]), size: 2, unreadOnly: true);

        self::assertSame([$unread[0]], $this->ids($second->entries));
        self::assertNull($second->olderCursor);
    }

    public function testAnUnreadPageGoesBackToTheNewestUnreadEntries(): void
    {
        [$user, $unread] = $this->entriesEveryOtherOneRead();

        $back = $this->query->page($this->id($user), after: $this->cursorAt($unread[0]), size: 2, unreadOnly: true);

        self::assertSame([$unread[2], $unread[1]], $this->ids($back->entries));
    }

    public function testAPageOfAllEntriesKeepsTheReadOnes(): void
    {
        [$user] = $this->entriesEveryOtherOneRead();

        $page = $this->query->page($this->id($user), size: InboxPage::OVERVIEW_PAGE_SIZE);

        self::assertCount(5, $page->entries);
    }

    public function testFindHydratesTheEntry(): void
    {
        $user = UserFactory::createOne();
        $notification = NotificationFactory::createOne([
            'recipient' => $user,
            'parameters' => ['importName' => 'Januar', 'rows' => 12],
            'actionRoute' => 'app_import_show',
            'actionParameters' => ['id' => 7],
            'accessScope' => NotificationAccessScope::Role,
            'requiredRole' => 'ROLE_ADMIN',
            'scopeReferenceId' => 3,
        ]);
        $this->testState->markRead($notification, new \DateTimeImmutable('2026-10-22 09:00:00'));

        $entry = $this->query->find($this->id($user), (int) $notification->getId());

        self::assertNotNull($entry);
        self::assertSame(
            [['importName' => 'Januar', 'rows' => 12], 'app_import_show', ['id' => 7], NotificationAccessScope::Role, 'ROLE_ADMIN', 3, '2026-10-22 09:00:00'],
            [$entry->parameters, $entry->actionRoute, $entry->actionParameters, $entry->accessScope, $entry->requiredRole, $entry->scopeReferenceId, $entry->readAt?->format('Y-m-d H:i:s')],
        );
    }

    public function testFindIgnoresEntriesOfOtherUsers(): void
    {
        $notification = NotificationFactory::createOne();

        $entry = $this->query->find((int) UserFactory::createOne()->getId(), (int) $notification->getId());

        self::assertNull($entry);
    }

    public function testFindIgnoresStoredParametersThatAreNotAnObject(): void
    {
        $user = UserFactory::createOne();
        $notification = NotificationFactory::createOne(['recipient' => $user]);
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE notification SET parameters = :scalar, action_parameters = :list WHERE id = :id',
            ['scalar' => '"text"', 'list' => '{"id": 3, "nested": {"a": 1}, "0": "x"}', 'id' => $notification->getId()],
        );

        $entry = $this->query->find($this->id($user), (int) $notification->getId());

        self::assertNotNull($entry);
        self::assertSame([[], ['id' => 3]], [$entry->parameters, $entry->actionParameters]);
    }

    /**
     * @return array{User, list<int>} the user and the ids, oldest first
     */
    private function fiveEntriesAtTheSameTime(): array
    {
        $user = UserFactory::createOne();
        $ids = [];
        foreach (range(1, 5) as $ignored) {
            $ids[] = $this->entry($user, '2026-10-10 10:00:00');
        }

        return [$user, $ids];
    }

    /**
     * @return array{User, list<int>} the user and the ids of the unread entries, oldest first
     */
    private function entriesEveryOtherOneRead(): array
    {
        $user = UserFactory::createOne();
        $unread = [$this->entry($user, '2026-10-10 10:00:00')];
        $this->markRead($this->entry($user, '2026-10-10 11:00:00'));
        $unread[] = $this->entry($user, '2026-10-10 12:00:00');
        $this->markRead($this->entry($user, '2026-10-10 13:00:00'));
        $unread[] = $this->entry($user, '2026-10-10 14:00:00');

        return [$user, $unread];
    }

    private function entry(User $user, string $createdAt): int
    {
        return (int) NotificationFactory::createOne(['recipient' => $user, 'createdAt' => new \DateTimeImmutable($createdAt)])->getId();
    }

    private function markRead(int $id): void
    {
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE notification SET read_at = '2026-10-11 10:00:00' WHERE id = ?", [$id]);
    }

    private function cursorAt(int $id): InboxCursor
    {
        $createdAt = (string) self::getContainer()->get(Connection::class)->fetchOne('SELECT created_at FROM notification WHERE id = ?', [$id]);

        return new InboxCursor(new \DateTimeImmutable($createdAt), $id);
    }

    private function id(User $user): int
    {
        return (int) $user->getId();
    }

    /**
     * @param list<InboxEntry> $entries
     *
     * @return list<int>
     */
    private function ids(array $entries): array
    {
        return array_map(static fn (InboxEntry $entry): int => $entry->id, $entries);
    }
}
