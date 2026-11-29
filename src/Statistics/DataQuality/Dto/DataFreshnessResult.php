<?php

declare(strict_types=1);

namespace App\Statistics\DataQuality\Dto;

/**
 * Hospitals whose data stop before the reference day of the period (#578). A hint only; not part of the overall level.
 */
final readonly class DataFreshnessResult
{
    /**
     * @param list<array{id: int, name: string, lastDay: \DateTimeImmutable}> $staleHospitals oldest data first
     */
    public function __construct(
        public \DateTimeImmutable $referenceDay,
        public bool $runningPeriod,
        public int $hospitalsWithData,
        public array $staleHospitals,
    ) {
    }
}
