<?php

declare(strict_types=1);

namespace App\DataFixtures\SampleData\Infrastructure\Query;

/**
 * The hospitals a plugin may add sample data to, and the days of their synthetic allocations.
 */
final readonly class SampleDataHospitals
{
    /**
     * @param list<int>    $hospitalIds
     * @param list<string> $skipped     names of the hospitals left out because of real imports in the period
     */
    public function __construct(
        public array $hospitalIds,
        public array $skipped,
        public ?\DateTimeImmutable $firstDay,
        public ?\DateTimeImmutable $lastDay,
    ) {
    }
}
