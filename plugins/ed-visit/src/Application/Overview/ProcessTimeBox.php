<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Overview;

/**
 * One box of the process time box plot: an MTS category of one interval, drawn from one valid duration on (#2876).
 * Without valid durations every value is null.
 */
final readonly class ProcessTimeBox
{
    public int $valid;

    /** @var list<float>|null P10, Q1, median, Q3, P90 */
    public ?array $values;

    public function __construct(
        public string $category,
        ProcessTimeDistribution $distribution,
    ) {
        $this->valid = $distribution->valid;
        $values = [$distribution->p10, $distribution->q1, $distribution->median, $distribution->q3, $distribution->p90];
        $this->values = $distribution->valid <= 0 || \in_array(null, $values, true) ? null : array_map(floatval(...), $values);
    }
}
