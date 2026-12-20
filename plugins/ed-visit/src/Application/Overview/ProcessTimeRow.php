<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Overview;

/**
 * One process interval of the overview. Median and quartiles come from the valid durations: none without valid
 * durations, and from a single valid duration the median is that duration (#2876).
 */
final readonly class ProcessTimeRow
{
    public ProcessInterval $interval;

    public int $valid;

    public int $missing;

    public int $negative;

    public int $implausible;

    public ?float $q1;

    public ?float $median;

    public ?float $q3;

    public function __construct(ProcessTimeStatistics $statistics)
    {
        $this->interval = $statistics->interval;
        $this->valid = $statistics->valid;
        $this->missing = $statistics->missing;
        $this->negative = $statistics->negative;
        $this->implausible = $statistics->implausible;
        $this->median = $statistics->valid > 0 ? $statistics->median : null;
        // Quartiles of a single value say nothing about a spread.
        $this->q1 = $statistics->valid > 1 ? $statistics->q1 : null;
        $this->q3 = $statistics->valid > 1 ? $statistics->q3 : null;
    }
}
