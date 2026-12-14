<?php

declare(strict_types=1);

namespace App\Engagement\Application;

use App\Notification\Application\Contract\NotificationEmailFooterInterface;

/**
 * The footer the delivered reminder gets from the notification system, for the preview command (#2277).
 */
final readonly class MonthlyReminderEmailFooter
{
    public function __construct(private NotificationEmailFooterInterface $footer)
    {
    }

    /**
     * @return array{text: string, settingsUrl: ?string}
     */
    public function forLocale(string $locale): array
    {
        return $this->footer->footer(MonthlyReminderNotificationType::TYPE, $locale);
    }
}
