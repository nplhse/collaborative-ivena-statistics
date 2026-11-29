<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Infrastructure\Announcement;

use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Domain\Enum\NotificationCategory;
use App\Notification\Domain\Enum\NotificationChannel;
use App\Notification\Infrastructure\Announcement\NewFeatureNotification;
use PHPUnit\Framework\TestCase;

final class NewFeatureNotificationTest extends TestCase
{
    public function testIsAConfigurableInAppAnnouncement(): void
    {
        $definition = NotificationRegistry::readDefinition(NewFeatureNotification::class);

        self::assertNotNull($definition);
        self::assertSame(
            [NewFeatureNotification::TYPE, NotificationCategory::Announcements, [NotificationChannel::InApp], true],
            [$definition->type, $definition->category, $definition->defaultChannels, $definition->configurable],
        );
    }
}
