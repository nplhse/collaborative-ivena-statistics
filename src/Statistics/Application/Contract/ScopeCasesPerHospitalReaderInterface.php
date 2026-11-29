<?php

declare(strict_types=1);

namespace App\Statistics\Application\Contract;

/**
 * Cases per scope and hospital since a point in time, the input of the scope choices' comparison rule (#1857).
 */
interface ScopeCasesPerHospitalReaderInterface
{
    /**
     * @return array<int, array<int, int>> state id => hospital id => number of cases
     */
    public function byState(\DateTimeImmutable $from): array;

    /**
     * @return array<int, array<int, int>> dispatch area id => hospital id => number of cases
     */
    public function byDispatchArea(\DateTimeImmutable $from): array;

    /**
     * @return list<array{location: int, tier: int, hospital: int, cases: int}> per projection location and tier code
     */
    public function byLocationAndTier(\DateTimeImmutable $from): array;
}
