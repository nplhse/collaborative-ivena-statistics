<?php

declare(strict_types=1);

namespace App\Analytics\UI\Console\Input;

use Symfony\Component\Console\Attribute\Option;

final class AnalyticsAggregateInput
{
    #[Option(description: 'First day to aggregate (YYYY-MM-DD, Europe/Berlin); without --to through yesterday.')]
    public ?string $from = null;

    #[Option(description: 'Last day to aggregate (YYYY-MM-DD, inclusive); needs --from.')]
    public ?string $to = null;

    #[Option(description: 'Without --from: number of completed days to aggregate ending yesterday (default: 1).')]
    public ?int $days = null;

    #[Option(description: 'Skip raw-data cleanup after aggregation.', name: 'no-cleanup')]
    public bool $noCleanup = false;

    #[Option(description: 'Only run raw-data cleanup (no aggregation).', name: 'cleanup-only')]
    public bool $cleanupOnly = false;

    #[Option(description: 'Write the aggregates and delete expired raw rows; without it the command only previews both.')]
    public bool $apply = false;
}
