<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Notification;

use App\Notification\Application\Definition\AppNotification;
use App\Notification\Application\Definition\NotificationDefinition;
use App\Notification\Domain\Enum\NotificationCategory;
use App\Notification\Domain\Enum\NotificationChannel;

/**
 * An administrator approved or rejected the requester's hospital assignment request (#975).
 *
 * @psalm-suppress UnusedClass Collected by NotificationDefinitionPass through #[NotificationDefinition].
 */
#[NotificationDefinition(
    type: self::TYPE,
    category: NotificationCategory::Account,
    defaultChannels: [NotificationChannel::InApp, NotificationChannel::Email],
    availableChannels: [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Toast],
)]
final class HospitalAssignmentDecidedNotification extends AppNotification
{
    public const string TYPE = 'hospital_assignment.decided';

    /**
     * Approved in green, rejected in red.
     */
    #[\Override]
    public static function emailTone(array $parameters): string
    {
        return 'approved' === ($parameters['decision'] ?? null) ? 'success' : 'danger';
    }
}
