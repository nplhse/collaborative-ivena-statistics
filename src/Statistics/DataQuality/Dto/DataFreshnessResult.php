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
        /** Stale hospitals left out of $staleHospitals because the viewer has no access to them (#2802). */
        public int $otherStaleHospitals = 0,
    ) {
    }

    /**
     * Keeps the names of the viewer's own hospitals and counts the others (#2802).
     *
     * @param list<int>|null $ownHospitalIds null for administrators, who see every hospital
     */
    public function visibleTo(?array $ownHospitalIds): self
    {
        if (null === $ownHospitalIds) {
            return $this;
        }

        $own = array_values(array_filter(
            $this->staleHospitals,
            static fn (array $hospital): bool => \in_array($hospital['id'], $ownHospitalIds, true),
        ));

        return new self(
            $this->referenceDay,
            $this->runningPeriod,
            $this->hospitalsWithData,
            $own,
            $this->rhythmReferenceDays,
            $this->otherStaleHospitals + \count($this->staleHospitals) - \count($own),
        );
    }

    public function staleCount(): int
    {
        return \count($this->staleHospitals) + $this->otherStaleHospitals;
    }

    public function followsRhythms(): bool
    {
        return [] !== $this->rhythmReferenceDays;
    }
}
