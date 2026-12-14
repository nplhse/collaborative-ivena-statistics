<?php

declare(strict_types=1);

namespace App\Statistics\Application\Message;

/**
 * Retries a refresh of the overview materialized views that failed right after an import or a deletion (#578).
 * The handler throws while a view still fails, so Messenger retries it and finally moves it to the failure transport.
 */
final readonly class RefreshOverviewMaterializedViews
{
    public function __construct(public string $reason)
    {
    }
}
