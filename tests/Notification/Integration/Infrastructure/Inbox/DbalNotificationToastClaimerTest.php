<?php

declare(strict_types=1);

namespace App\Tests\Notification\Integration\Infrastructure\Inbox;

use App\Notification\Application\Inbox\ClaimedToast;
use App\Notification\Domain\Entity\Notification;
use App\Notification\Domain\Enum\NotificationPriority;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Notification\Infrastructure\Inbox\DbalNotificationToastClaimer;
use App\Notification\Infrastructure\Query\NotificationSubjectResolver;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Notification\NotificationTestState;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;

final class DbalNotificationToastClaimerTest extends DatabaseKernelTestCase
{
    private Connection $connection;
    private DbalNotificationToastClaimer $claimer;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->claimer = new DbalNotificationToastClaimer($this->connection, self::getContainer()->get(NotificationSubjectResolver::class));
        $this->now = new \DateTimeImmutable('2026-10-22 15:00:00');
    }

    public function testClaimsPendingToastsOldestFirst(): void
    {
        $user = UserFactory::createOne();
        $newer = $this->toast($user, '2026-10-22 14:59:00');
        $older = $this->toast($user, '2026-10-22 14:58:00');

        $claimed = $this->claimer->claim((int) $user->getId(), $this->now, 10);

        self::assertSame([$older->getId(), $newer->getId()], array_map(static fn (ClaimedToast $toast): int => $toast->entry->id, $claimed));
    }

    public function testAClaimedToastCarriesPriorityTypeAndParameters(): void
    {
        $user = UserFactory::createOne();
        $this->toast($user, '2026-10-22 14:59:00', ['type' => 'test.toast', 'priority' => NotificationPriority::High, 'parameters' => ['importName' => 'Januar']]);

        $claimed = $this->claimer->claim((int) $user->getId(), $this->now, 10);

        self::assertCount(1, $claimed);
        self::assertSame(
            [NotificationPriority::High, 'test.toast', ['importName' => 'Januar']],
            [$claimed[0]->priority, $claimed[0]->type, $claimed[0]->entry->parameters],
        );
    }

    public function testClaimingStoresTheClaimTime(): void
    {
        $user = UserFactory::createOne();
        $toast = $this->toast($user, '2026-10-22 14:59:00');

        $this->claimer->claim((int) $user->getId(), $this->now, 10);

        self::assertSame('2026-10-22 15:00:00', $this->connection->fetchOne('SELECT toast_claimed_at FROM notification WHERE id = ?', [$toast->getId()]));
    }

    public function testAToastIsHandedOutOnlyOnce(): void
    {
        $user = UserFactory::createOne();
        $this->toast($user, '2026-10-22 14:59:00');
        $this->claimer->claim((int) $user->getId(), $this->now, 10);

        $claimed = $this->claimer->claim((int) $user->getId(), $this->now, 10);

        self::assertSame([], $claimed);
    }

    public function testSkipsExpiredReadRemovedHiddenAndForeignToasts(): void
    {
        $user = UserFactory::createOne();
        $state = new NotificationTestState($this->connection);

        NotificationFactory::createOne(['recipient' => $user, 'createdAt' => $this->now->modify('-10 minutes'), 'toastPendingUntil' => $this->now->modify('-5 minutes')]);
        NotificationFactory::createOne(['recipient' => $user, 'createdAt' => $this->now]);
        NotificationFactory::createOne(['recipient' => $user, 'createdAt' => $this->now, 'toastPendingUntil' => $this->now->modify('+5 minutes'), 'inAppVisible' => false]);
        $state->markRead($this->toast($user, '2026-10-22 14:59:00'), $this->now);
        $state->markRemoved($this->toast($user, '2026-10-22 14:59:00'), $this->now);
        $this->toast(UserFactory::createOne(), '2026-10-22 14:59:00');

        self::assertSame([], $this->claimer->claim((int) $user->getId(), $this->now, 10));
    }

    public function testClaimsNoMoreThanTheLimitOldestFirst(): void
    {
        $user = UserFactory::createOne();
        $first = $this->toast($user, '2026-10-22 14:57:00');
        $this->toast($user, '2026-10-22 14:58:00');

        $claimed = $this->claimer->claim((int) $user->getId(), $this->now, 1);

        self::assertSame([$first->getId()], array_map(static fn (ClaimedToast $toast): int => $toast->entry->id, $claimed));
    }

    public function testToastsBeyondTheLimitStayPendingForTheNextPoll(): void
    {
        $user = UserFactory::createOne();
        $this->toast($user, '2026-10-22 14:57:00');
        $second = $this->toast($user, '2026-10-22 14:58:00');
        $this->claimer->claim((int) $user->getId(), $this->now, 1);

        $claimed = $this->claimer->claim((int) $user->getId(), $this->now, 1);

        self::assertSame([$second->getId()], array_map(static fn (ClaimedToast $toast): int => $toast->entry->id, $claimed));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function toast(User $user, string $createdAt, array $attributes = []): Notification
    {
        $created = new \DateTimeImmutable($createdAt);

        return NotificationFactory::createOne([
            'recipient' => $user,
            'createdAt' => $created,
            'toastPendingUntil' => $created->modify('+5 minutes'),
            ...$attributes,
        ]);
    }
}
