<?php

declare(strict_types=1);

namespace App\Tests\Support\Notification\Type;

use App\Notification\Application\Definition\AppNotification;
use App\Notification\Application\Definition\NotificationDefinition;
use App\Notification\Domain\Enum\NotificationCategory;
use App\Notification\Domain\Enum\NotificationChannel;

/**
 * Adds the locale it was asked for as the parameter "locale", so a test can read which locale the texts get.
 */
#[NotificationDefinition(
    type: 'test.localized',
    category: NotificationCategory::Announcements,
    defaultChannels: [NotificationChannel::InApp, NotificationChannel::Email],
    availableChannels: [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Toast],
)]
final class LocalizedTestNotification extends AppNotification
{
    #[\Override]
    public static function displayParameters(array $parameters, string $locale): array
    {
        return [...$parameters, 'locale' => $locale];
    }

    /**
     * "info" from the stored parameters, "danger" if it were given the display parameters by mistake.
     */
    #[\Override]
    public static function emailTone(array $parameters): string
    {
        return isset($parameters['locale']) ? 'danger' : 'info';
    }
}
