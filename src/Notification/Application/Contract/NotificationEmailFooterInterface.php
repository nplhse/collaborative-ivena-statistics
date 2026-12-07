<?php

declare(strict_types=1);

namespace App\Notification\Application\Contract;

/**
 * The footer of every notification email (#1991): why the recipient gets it and, for a type they can switch off, the
 * link to its setting. Used by the delivery and by previews that render an email outside the delivery (#2277).
 */
interface NotificationEmailFooterInterface
{
    /**
     * @return array{text: string, settingsUrl: ?string}
     */
    public function footer(string $type, string $locale): array;
}
