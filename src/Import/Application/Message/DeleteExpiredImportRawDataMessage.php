<?php

declare(strict_types=1);

namespace App\Import\Application\Message;

/**
 * Scheduler job `import_raw_data_retention` (#1574): deletes source files and rejected rows of imports after the
 * retention period, while the switch `app.import.raw_data_retention.enabled` is on. Carries no data.
 */
final readonly class DeleteExpiredImportRawDataMessage
{
}
