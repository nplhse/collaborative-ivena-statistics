<?php

declare(strict_types=1);

namespace App\DataFixtures\SampleData\Application\Event;

use Symfony\Component\Console\Output\OutputInterface;

/**
 * The application has sample data, and a plugin may add its own to it (ADR 061).
 *
 * It describes what exists and orders nothing: a listener may cover only a part, and a hospital may have allocations in
 * only a part of the period. A listener stays within these hospitals and this period, can run again without duplicates
 * and starts no rebuild of the statistics. The command does that once after all listeners.
 */
final readonly class SampleDataGenerated
{
    /**
     * @param list<int>          $hospitalIds hospitals with synthetic allocations and without real imports in the period
     * @param \DateTimeImmutable $firstDay    day of the first synthetic allocation, at midnight
     * @param \DateTimeImmutable $lastDay     day of the last synthetic allocation, at midnight; the day itself is included
     * @param string             $profile     configured fixture profile (FIXTURES_PROFILE), a hint for the volume
     * @param int                $seed        configured seed, from which a plugin derives its own random streams
     * @param OutputInterface    $output      for messages about what the listener created
     */
    public function __construct(
        public array $hospitalIds,
        public \DateTimeImmutable $firstDay,
        public \DateTimeImmutable $lastDay,
        public string $profile,
        public int $seed,
        public OutputInterface $output,
    ) {
    }
}
