<?php

declare(strict_types=1);

namespace App\Kpi\UI\Console\Input;

use Symfony\Component\Console\Attribute\Option;

final class KpiAggregateInput
{
    #[Option(description: 'First day to aggregate (YYYY-MM-DD, Europe/Berlin); without --to through yesterday.')]
    public ?string $from = null;

    #[Option(description: 'Last day to aggregate (YYYY-MM-DD, inclusive); needs --from.')]
    public ?string $to = null;

    #[Option(description: 'Without --from: number of days to aggregate ending yesterday (default: 30; 365 covers every dashboard period).')]
    public ?int $days = null;

    #[Option(description: 'Write the aggregates; without it the command only shows the days it would aggregate.')]
    public bool $apply = false;
}
