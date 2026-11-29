<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Domain\Entity;

use App\Notification\Domain\Entity\Notification;
use App\Notification\Domain\Entity\NotificationDelivery;
use App\Notification\Domain\Enum\NotificationAccessScope;
use App\Notification\Domain\Enum\NotificationCategory;
use App\Notification\Domain\Enum\NotificationChannel;
use App\Notification\Domain\Enum\NotificationDeliveryStatus;
use App\Notification\Domain\Enum\NotificationPriority;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;

final class NotificationDeliveryTest extends TestCase
{
    public function testANewDeliveryIsPendingWithoutAttempts(): void
    {
        $delivery = new NotificationDelivery($this->notification(), NotificationChannel::Email, new \DateTimeImmutable('2026-10-23 08:00:00'));

        self::assertSame(
            [NotificationDeliveryStatus::Pending, 0, null, '2026-10-23 08:00:00'],
            [$delivery->getStatus(), $delivery->getAttemptCount(), $delivery->getReasonCode(), $delivery->getStatusChangedAt()->format('Y-m-d H:i:s')],
        );
    }

    private function notification(): Notification
    {
        return new Notification(
            recipient: new User(),
            type: 'test.email',
            category: NotificationCategory::Announcements,
            priority: NotificationPriority::Normal,
            translationDomain: 'notification',
            titleKey: 'test.email.title',
            messageKey: 'test.email.message',
            accessScope: NotificationAccessScope::None,
            inAppVisible: false,
            createdAt: new \DateTimeImmutable('2026-10-23 08:00:00'),
        );
    }
}
