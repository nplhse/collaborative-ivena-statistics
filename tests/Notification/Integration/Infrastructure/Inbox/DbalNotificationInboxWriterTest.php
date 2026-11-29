<?php

declare(strict_types=1);

namespace App\Tests\Notification\Integration\Infrastructure\Inbox;

use App\Notification\Domain\Entity\Notification;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Notification\Infrastructure\Factory\NotificationRecipientStateFactory;
use App\Notification\Infrastructure\Inbox\DbalNotificationInboxWriter;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Notification\NotificationTestState;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\MockClock;

/**
 * Every recipient starts with version 1; each change that touches the inbox raises it by one. The clock stands
 * at 2026-10-22 15:00:00.
 */
final class DbalNotificationInboxWriterTest extends DatabaseKernelTestCase
{
    private Connection $connection;

    private DbalNotificationInboxWriter $writer;

    private NotificationTestState $testState;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->writer = new DbalNotificationInboxWriter($this->connection, new MockClock('2026-10-22 15:00:00'));
        $this->testState = new NotificationTestState($this->connection);
    }

    public function testMarkReadSetsTheReadTimeAndLowersTheCounter(): void
    {
        $user = $this->userWithState(unread: 2);
        $notification = NotificationFactory::createOne(['recipient' => $user]);

        $changed = $this->writer->markRead($this->id($user), (int) $notification->getId());

        self::assertTrue($changed);
        self::assertSame('2026-10-22 15:00:00', $this->column('read_at', $notification));
        self::assertSame(['version' => 2, 'unread' => 1], $this->state($user));
    }

    public function testMarkReadOfAReadEntryChangesNothing(): void
    {
        $user = $this->userWithState(unread: 1);
        $notification = NotificationFactory::createOne(['recipient' => $user]);
        $this->writer->markRead($this->id($user), (int) $notification->getId());

        $changed = $this->writer->markRead($this->id($user), (int) $notification->getId());

        self::assertFalse($changed);
        self::assertSame(['version' => 2, 'unread' => 0], $this->state($user));
    }

    public function testMarkReadIgnoresEntriesOfOtherUsers(): void
    {
        $user = $this->userWithState(unread: 1);
        $foreign = NotificationFactory::createOne();

        $changed = $this->writer->markRead($this->id($user), (int) $foreign->getId());

        self::assertFalse($changed);
        self::assertSame(['version' => 1, 'unread' => 1], $this->state($user));
    }

    public function testMarkReadIgnoresRemovedEntries(): void
    {
        $user = $this->userWithState(unread: 1);
        $removed = NotificationFactory::createOne(['recipient' => $user]);
        $this->testState->markRemoved($removed, new \DateTimeImmutable('2026-10-22 14:00:00'));

        $changed = $this->writer->markRead($this->id($user), (int) $removed->getId());

        self::assertFalse($changed);
        self::assertSame(['version' => 1, 'unread' => 1], $this->state($user));
    }

    public function testTheCounterNeverDropsBelowZero(): void
    {
        $user = $this->userWithState(unread: 0);
        $notification = NotificationFactory::createOne(['recipient' => $user]);

        $this->writer->markRead($this->id($user), (int) $notification->getId());

        self::assertSame(['version' => 2, 'unread' => 0], $this->state($user));
    }

    public function testMarkAllReadChangesOnlyOwnUnreadEntries(): void
    {
        $user = $this->userWithState(unread: 3);
        NotificationFactory::createMany(3, ['recipient' => $user]);
        $foreign = NotificationFactory::createOne();

        $changed = $this->writer->markAllRead($this->id($user));

        self::assertSame(3, $changed);
        self::assertSame(['version' => 2, 'unread' => 0], $this->state($user));
        self::assertNull($this->column('read_at', $foreign));
    }

    public function testMarkAllReadWithoutUnreadEntriesChangesNothing(): void
    {
        $user = $this->userWithState(unread: 0);

        $changed = $this->writer->markAllRead($this->id($user));

        self::assertSame(0, $changed);
        self::assertSame(['version' => 1, 'unread' => 0], $this->state($user));
    }

    public function testMarkReadManyChangesOnlyOwnUnreadEntriesOnce(): void
    {
        $user = $this->userWithState(unread: 3);
        $unread = NotificationFactory::createMany(2, ['recipient' => $user]);
        $alreadyRead = NotificationFactory::createOne(['recipient' => $user]);
        $this->testState->markRead($alreadyRead, new \DateTimeImmutable('2026-10-22 10:00:00'));
        $foreign = NotificationFactory::createOne();

        $changed = $this->writer->markReadMany($this->id($user), [
            (int) $unread[0]->getId(),
            (int) $unread[1]->getId(),
            (int) $unread[1]->getId(),
            (int) $alreadyRead->getId(),
            (int) $foreign->getId(),
        ]);

        self::assertSame(2, $changed);
        self::assertSame(['version' => 2, 'unread' => 1], $this->state($user));
        self::assertNull($this->column('read_at', $foreign));
    }

    public function testMarkReadManyWithoutIdsChangesNothing(): void
    {
        $user = $this->userWithState(unread: 1);

        $changed = $this->writer->markReadMany($this->id($user), []);

        self::assertSame(0, $changed);
        self::assertSame(['version' => 1, 'unread' => 1], $this->state($user));
    }

    public function testRemovingAnUnreadEntryLowersTheCounter(): void
    {
        $user = $this->userWithState(unread: 1);
        $unread = NotificationFactory::createOne(['recipient' => $user]);

        $changed = $this->writer->remove($this->id($user), (int) $unread->getId());

        self::assertTrue($changed);
        self::assertSame('2026-10-22 15:00:00', $this->column('removed_at', $unread));
        self::assertSame(['version' => 2, 'unread' => 0], $this->state($user));
    }

    public function testRemovingAReadEntryKeepsTheCounter(): void
    {
        $user = $this->userWithState(unread: 0);
        $read = NotificationFactory::createOne(['recipient' => $user]);
        $this->testState->markRead($read, new \DateTimeImmutable('2026-10-22 10:00:00'));

        $changed = $this->writer->remove($this->id($user), (int) $read->getId());

        self::assertTrue($changed);
        self::assertSame(['version' => 2, 'unread' => 0], $this->state($user));
    }

    public function testRemovingARemovedEntryChangesNothing(): void
    {
        $user = $this->userWithState(unread: 0);
        $removed = NotificationFactory::createOne(['recipient' => $user]);
        $this->testState->markRemoved($removed, new \DateTimeImmutable('2026-10-22 14:00:00'));

        $changed = $this->writer->remove($this->id($user), (int) $removed->getId());

        self::assertFalse($changed);
        self::assertSame(['version' => 1, 'unread' => 0], $this->state($user));
    }

    public function testRemovingAForeignEntryChangesNothing(): void
    {
        $user = $this->userWithState(unread: 0);
        $foreign = NotificationFactory::createOne();

        $changed = $this->writer->remove($this->id($user), (int) $foreign->getId());

        self::assertFalse($changed);
        self::assertNull($this->column('removed_at', $foreign));
    }

    public function testRemoveManyRemovesOwnEntriesAndCountsOnlyUnreadOnes(): void
    {
        $user = $this->userWithState(unread: 2);
        $unread = NotificationFactory::createOne(['recipient' => $user]);
        NotificationFactory::createOne(['recipient' => $user]);
        $read = NotificationFactory::createOne(['recipient' => $user]);
        $this->testState->markRead($read, new \DateTimeImmutable('2026-10-22 10:00:00'));
        $foreign = NotificationFactory::createOne();

        $changed = $this->writer->removeMany($this->id($user), [(int) $unread->getId(), (int) $read->getId(), (int) $foreign->getId()]);

        self::assertSame(2, $changed);
        self::assertSame(['version' => 2, 'unread' => 1], $this->state($user));
        self::assertNull($this->column('removed_at', $foreign));
    }

    public function testRemoveManyWithoutIdsChangesNothing(): void
    {
        $user = $this->userWithState(unread: 1);

        $changed = $this->writer->removeMany($this->id($user), []);

        self::assertSame(0, $changed);
        self::assertSame(['version' => 1, 'unread' => 1], $this->state($user));
    }

    public function testRemoveAllRemovesEveryOwnEntry(): void
    {
        $user = $this->userWithState(unread: 1);
        NotificationFactory::createOne(['recipient' => $user]);
        $read = NotificationFactory::createOne(['recipient' => $user]);
        $this->testState->markRead($read, new \DateTimeImmutable('2026-10-22 10:00:00'));
        $foreign = NotificationFactory::createOne();

        $changed = $this->writer->removeAll($this->id($user));

        self::assertSame(2, $changed);
        self::assertSame(['version' => 2, 'unread' => 0], $this->state($user));
        self::assertNull($this->column('removed_at', $foreign));
    }

    public function testRemoveAllWithNothingLeftChangesNothing(): void
    {
        $user = $this->userWithState(unread: 0);

        $changed = $this->writer->removeAll($this->id($user));

        self::assertSame(0, $changed);
        self::assertSame(['version' => 1, 'unread' => 0], $this->state($user));
    }

    public function testRemoveAllUnreadKeepsReadEntries(): void
    {
        $user = $this->userWithState(unread: 2);
        $unread = NotificationFactory::createMany(2, ['recipient' => $user]);
        $read = NotificationFactory::createOne(['recipient' => $user]);
        $this->testState->markRead($read, new \DateTimeImmutable('2026-10-22 10:00:00'));

        $changed = $this->writer->removeAll($this->id($user), unreadOnly: true);

        self::assertSame(2, $changed);
        self::assertSame(['version' => 2, 'unread' => 0], $this->state($user));
        self::assertNull($this->column('removed_at', $read));
        self::assertNotNull($this->column('removed_at', $unread[0]));
    }

    private function userWithState(int $unread): User
    {
        $user = UserFactory::createOne();
        NotificationRecipientStateFactory::createOne(['user' => $user, 'version' => 1, 'unreadCount' => $unread]);

        return $user;
    }

    private function id(User $user): int
    {
        return (int) $user->getId();
    }

    private function column(string $column, Notification $notification): mixed
    {
        return $this->connection->fetchOne(\sprintf('SELECT %s FROM notification WHERE id = ?', $column), [$notification->getId()]);
    }

    /**
     * @return array{version: int, unread: int}
     */
    private function state(User $user): array
    {
        $row = $this->connection->fetchAssociative('SELECT version, unread_count FROM notification_recipient_state WHERE user_id = ?', [$user->getId()]);
        self::assertIsArray($row);

        return ['version' => (int) $row['version'], 'unread' => (int) $row['unread_count']];
    }
}
