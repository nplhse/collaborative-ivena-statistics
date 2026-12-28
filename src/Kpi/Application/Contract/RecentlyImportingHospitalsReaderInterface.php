<?php

declare(strict_types=1);

namespace App\Kpi\Application\Contract;

/**
 * Hospitals with a recent successful import, for the fallback of the active hospitals count (#2111, K1, #2656).
 */
interface RecentlyImportingHospitalsReaderInterface
{
    /**
     * Hospitals that participate today and had at least one successful import (completed or partial) in the last 30
     * Berlin calendar days including today.
     *
     * @return list<int>
     */
    public function participatingHospitalIdsWithSuccessfulImportLast30Days(): array;

    /**
     * Hospitals that participate today and had at least one successful import (completed or partial) on a Berlin
     * calendar day from `$from` up to `$toExclusive` (#2656).
     *
     * @return list<int>
     */
    public function participatingHospitalIdsWithSuccessfulImportBetween(\DateTimeImmutable $from, \DateTimeImmutable $toExclusive): array;
}
