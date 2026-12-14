<?php

declare(strict_types=1);

namespace App\Shared\Application\Audit\Message;

/**
 * Scheduler job `audit_connection_data_retention` (#1573, decision D10): removes IP address and user agent from audit
 * entries older than 90 days. Carries no data.
 */
final readonly class EraseExpiredAuditConnectionDataMessage
{
}
