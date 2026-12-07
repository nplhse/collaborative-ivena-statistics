<?php

declare(strict_types=1);

namespace App\Statistics\DataQuality\Dto;

/**
 * Hospitals whose data stop before the reference day of the period (#578). A hint only; not part of the overall level.
 *
 * In a period that reaches today the reference day depends on the hospital's submission rhythm (ADR 051).
 * $referenceDay is the one of monthly hospitals and of hospitals without a chosen rhythm; $rhythmReferenceDays holds
 * the day per rhythm, but only when the period reaches today and a hospital with data follows a quarterly or yearly
 * rhythm, so the drawer names one day whenever all hospitals share it.
 */
final readonly class DataFreshnessResult
{
    /**
     * @param list<array{id: int, name: string, lastDay: \DateTimeImmutable, rhythm: string, referenceDay: \DateTimeImmutable}> $staleHospitals      oldest data first
     * @param array<string, \DateTimeImmutable>                                                                                 $rhythmReferenceDays rhythm value => reference day
     */
    public function __construct(
        public \DateTimeImmutable $referenceDay,
        public bool $runningPeriod,
        public int $hospitalsWithData,
        public array $staleHospitals,
        public array $rhythmReferenceDays = [],
    ) {
    }

    public function followsRhythms(): bool
    {
        return [] !== $this->rhythmReferenceDays;
    }
}
