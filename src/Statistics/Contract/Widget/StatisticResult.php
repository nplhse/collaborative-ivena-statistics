<?php

declare(strict_types=1);

namespace App\Statistics\Contract\Widget;

/**
 * A median with quartiles and optional further percentiles, judged by its valid observations.
 */
final readonly class StatisticResult implements WidgetResultInterface
{
    /**
     * @param array<int, int>      $observationsByHospital    hospital id => valid observations
     * @param array<int, float>    $percentiles               percentile (1 to 99) => value, for example 90 => 125.0
     * @param array<int, int>|null $allObservationsByHospital hospital id => valid observations of the same population and
     *                                                        period in all assignments (ADR 058); required with the
     *                                                        policy `Shared`
     */
    public function __construct(
        public ?float $median,
        public ?float $q1,
        public ?float $q3,
        public array $observationsByHospital,
        public array $percentiles = [],
        public ?array $allObservationsByHospital = null,
    ) {
    }
}
