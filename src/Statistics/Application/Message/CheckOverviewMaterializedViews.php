<?php

declare(strict_types=1);

namespace App\Statistics\Application\Message;

/**
 * Daily scheduler job `statistics_mv_consistency` (#578): compares the overview materialized views with the projection
 * and refreshes the ones that drifted.
 */
final readonly class CheckOverviewMaterializedViews
{
}
