<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Notification;

use App\Notification\Application\Definition\AppNotification;
use App\Notification\Application\Definition\NotificationDefinition;
use App\Notification\Domain\Enum\NotificationCategory;
use App\Notification\Domain\Enum\NotificationChannel;

/**
 * The removal of a hospital's data that the recipient started finished or failed (#1539). It stores the hospital name
 * and the outcome and links the page that shows the steps.
 *
 * @psalm-suppress UnusedClass Collected by NotificationDefinitionPass through #[NotificationDefinition].
 */
#[NotificationDefinition(
    type: self::TYPE,
    category: NotificationCategory::Account,
    defaultChannels: [NotificationChannel::InApp, NotificationChannel::Email],
    availableChannels: [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Toast],
)]
final class HospitalDataRemovalFinishedNotification extends AppNotification
{
    public const string TYPE = 'hospital_data_removal.finished';

    /**
     * Finished in green, failed in red.
     */
    #[\Override]
    public static function emailTone(array $parameters): string
    {
        return 'completed' === ($parameters['outcome'] ?? null) ? 'success' : 'danger';
    }
}
