<?php

declare(strict_types=1);

namespace App\Import\Application\Message;

/**
 * Scheduler job `import_raw_data_retention` (#1574): deletes source files and rejected rows of imports after the
 * retention period, once `app.import.raw_data_retention.since` is set. Carries no data.
 */
final readonly class DeleteExpiredImportRawDataMessage
{
}
