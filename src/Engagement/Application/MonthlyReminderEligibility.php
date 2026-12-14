<?php

declare(strict_types=1);

namespace App\Engagement\Application;

use App\Allocation\Domain\Entity\Hospital;

/**
 * Whether a hospital can get the monthly reminder at all: it takes part and its owner has a verified email
 * address. Whether the owner wants the reminder (notification settings) is decided by MonthlyReminderSender.
 */
final class MonthlyReminderEligibility
{
    /**
     * @return string|null the error key, or null when the hospital can get the reminder
     */
    public static function errorFor(Hospital $hospital): ?string
    {
        if (!$hospital->isParticipating()) {
            return 'monthly_reminder.error.not_participating';
        }

        $owner = $hospital->getOwner();
        $verified = $owner?->isVerified();
        if (null === $verified) {
            return 'monthly_reminder.error.no_owner';
        }

        if ('' === trim((string) $owner?->getEmail())) {
            return 'monthly_reminder.error.no_email';
        }

        if (!$verified) {
            return 'monthly_reminder.error.email_not_verified';
        }

        return null;
    }
}
