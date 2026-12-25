<?php

declare(strict_types=1);

namespace App\Statistics\Contract\Widget;

/**
 * Cases per bucket. The buckets form one partition: every case of the population is in exactly one bucket, so a plugin
 * that counts missing values declares a bucket for them. The core computes the shares.
 */
final readonly class DistributionResult implements WidgetResultInterface
{
    /**
     * PHP turns a numeric key into an integer; the core uses it as text.
     *
     * @param array<array-key, array{cases: int, hospitalIds: list<int>}> $buckets            bucket key => cases and the
     *                                                                                        hospitals that contributed; a
     *                                                                                        bucket without cases may be left out
     * @param array<int, int>                                             $casesByHospital    hospital id => cases of the whole result
     * @param array<int, int>|null                                        $allCasesByHospital hospital id => cases of the same
     *                                                                                        population and period in all
     *                                                                                        assignments (ADR 058); required
     *                                                                                        with the policy `Shared`
     */
    public function __construct(
        public array $buckets,
        public array $casesByHospital,
        public ?array $allCasesByHospital = null,
    ) {
    }
}
