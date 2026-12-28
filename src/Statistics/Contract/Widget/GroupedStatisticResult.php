<?php

declare(strict_types=1);

namespace App\Statistics\Contract\Widget;

/**
 * One statistic per bucket, for example a box plot by triage category. Every observation is in exactly one bucket. The
 * core judges the whole result and every bucket on its own.
 */
final readonly class GroupedStatisticResult implements WidgetResultInterface
{
    /**
     * @param array<string, StatisticResult> $statistics                bucket key => statistic; a bucket without
     *                                                                  observations may be left out
     * @param array<int, int>|null           $allObservationsByHospital hospital id => valid observations of the same
     *                                                                  population and period in all assignments
     *                                                                  (ADR 058), over all buckets; required with the
     *                                                                  policy `Shared`. The single statistics leave
     *                                                                  their own value empty.
     */
    public function __construct(
        public array $statistics,
        public ?array $allObservationsByHospital = null,
    ) {
    }
}
