<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Application\Snapshot;

use App\Notification\Application\Contract\NotificationInboxQueryInterface;
use App\Notification\Application\Inbox\ClaimedToast;
use App\Notification\Application\Inbox\RecipientInboxState;
use App\Notification\Application\Snapshot\NotificationSnapshotProvider;
use App\Notification\Domain\Enum\NotificationPriority;
use App\Tests\Notification\Doubles\RecordingToastClaimer;
use App\Tests\Support\Notification\InboxEntries;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class NotificationSnapshotProviderTest extends TestCase
{
    public function testReadsTheBadgeStateOfTheRecipient(): void
    {
        $snapshot = $this->provider(new RecordingToastClaimer())->snapshot(7);

        self::assertSame([5, 2, []], [$snapshot->version, $snapshot->unreadCount, $snapshot->toasts]);
    }

    public function testThePageRenderClaimsNoToasts(): void
    {
        $claimer = new RecordingToastClaimer();

        $this->provider($claimer)->snapshot(7);

        self::assertSame([], $claimer->claims);
    }

    public function testAPollClaimsUpToTheLimitAtTheCurrentTime(): void
    {
        $claimer = new RecordingToastClaimer();

        $this->provider($claimer)->snapshot(7, claimToasts: true);

        self::assertSame([[7, '2026-10-22 12:00:00', NotificationSnapshotProvider::TOAST_CLAIM_LIMIT]], $claimer->claims);
    }

    public function testAPollCarriesTheClaimedToasts(): void
    {
        $toast = new ClaimedToast(InboxEntries::entry(3), NotificationPriority::High, 'test.toast');

        $snapshot = $this->provider(new RecordingToastClaimer([$toast]))->snapshot(7, claimToasts: true);

        self::assertSame([$toast], $snapshot->toasts);
    }

    private function provider(RecordingToastClaimer $claimer): NotificationSnapshotProvider
    {
        $query = $this->createStub(NotificationInboxQueryInterface::class);
        $query->method('state')->willReturn(new RecipientInboxState(version: 5, unreadCount: 2));

        return new NotificationSnapshotProvider($query, $claimer, new MockClock('2026-10-22 12:00:00'));
    }
}
