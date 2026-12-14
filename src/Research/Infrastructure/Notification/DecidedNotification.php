<?php

declare(strict_types=1);

namespace App\Research\Infrastructure\Notification;

use App\Notification\Application\Definition\AppNotification;
use App\Notification\Application\Definition\NotificationDefinition;
use App\Notification\Domain\Enum\NotificationCategory;
use App\Notification\Domain\Enum\NotificationChannel;

/**
 * What happened to the own request: returned, revision requested, approved, rejected, stopped or expired; to the
 * applicant (ADR 045).
 *
 * @psalm-suppress UnusedClass Collected by NotificationDefinitionPass through #[NotificationDefinition].
 */
#[NotificationDefinition(
    type: self::TYPE,
    category: NotificationCategory::Research,
    defaultChannels: [NotificationChannel::InApp, NotificationChannel::Email],
    availableChannels: [NotificationChannel::InApp, NotificationChannel::Email, NotificationChannel::Toast],
    translationDomain: 'research', position: 5,
)]
final class DecidedNotification extends AppNotification
{
    public const string TYPE = 'research.decided';

    /**
     * Approved in green, rejected or expired in red, outcomes that ask the applicant to act or wait as a warning.
     */
    #[\Override]
    public static function emailTone(array $parameters): string
    {
        return match ($parameters['outcome'] ?? null) {
            'approved' => 'success',
            'rejected', 'expired' => 'danger',
            'returned', 'revision_requested', 'stalled' => 'warning',
            default => 'info',
        };
    }
}
