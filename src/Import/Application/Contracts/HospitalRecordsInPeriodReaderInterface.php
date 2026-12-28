<?php

declare(strict_types=1);

namespace App\Import\Application\Contracts;

use App\Import\Application\DTO\HospitalRecordsInPeriod;

interface HospitalRecordsInPeriodReaderInterface
{
    /**
     * Allocations and MCI cases of the hospital created from the first to the last day, both included.
     */
    public function count(int $hospitalId, \DateTimeImmutable $firstDay, \DateTimeImmutable $lastDay): HospitalRecordsInPeriod;
}
