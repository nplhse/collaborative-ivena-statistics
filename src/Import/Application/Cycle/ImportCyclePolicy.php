<?php

declare(strict_types=1);

namespace App\Import\Application\Cycle;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Derives a hospital's usual upload cycle from its own history (#770): the median gap between its completed
 * allocation imports, at least `floor_days`. The next import is delayed after `delay_factor` cycles and overdue
 * (late) after `factor` cycles, at least `minimum_days`. Hospitals with fewer than `minimum_imports` imports in the history window are not judged.
 *
 * A hospital with a chosen submission rhythm gets the rhythm's fixed deadlines instead (#2101, ADR 051), judged from
 * its last import whatever its history; the derived cycle stays as the observed one.
 */
final readonly class ImportCyclePolicy
{
    private const float SECONDS_PER_DAY = 86_400.0;

    /** Defaults of `app.import.cycle.rhythms` (ADR 051). */
    private const array RHYTHM_DEADLINES = [
        'monthly' => ['expected_days' => 30, 'delayed_after_days' => 45, 'overdue_after_days' => 90],
        'quarterly' => ['expected_days' => 91, 'delayed_after_days' => 120, 'overdue_after_days' => 182],
        'yearly' => ['expected_days' => 365, 'delayed_after_days' => 425, 'overdue_after_days' => 545],
    ];

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        #[Autowire(param: 'app.import.cycle.factor')]
        private int $factor = 3,
        #[Autowire(param: 'app.import.cycle.delay_factor')]
        private float $delayFactor = 1.5,
        #[Autowire(param: 'app.import.cycle.floor_days')]
        private int $floorDays = 7,
        #[Autowire(param: 'app.import.cycle.minimum_days')]
        private int $minimumDays = 30,
        #[Autowire(param: 'app.import.cycle.minimum_imports')]
        private int $minimumImports = 4,
        /** @var array<string, array{expected_days: int, delayed_after_days: int, overdue_after_days: int}> */
        #[Autowire(param: 'app.import.cycle.rhythms')]
        private array $rhythmDeadlines = self::RHYTHM_DEADLINES,
    ) {
    }

    /**
     * @param non-empty-list<\DateTimeImmutable> $imports upload times, oldest first
     */
    public function assess(int $hospitalId, array $imports, \DateTimeImmutable $now): ?ImportCycleAssessment
    {
        $cycle = $this->observedCycleDays($imports);
        if (null === $cycle) {
            return null;
        }

        $overdueAfter = max($this->factor * $cycle, $this->minimumDays);

        return new ImportCycleAssessment(
            $hospitalId,
            $cycle,
            min((int) floor($this->delayFactor * (float) $cycle), $overdueAfter),
            $overdueAfter,
            $this->daysBetween(max($imports), $now),
            observedCycleDays: $cycle,
        );
    }

    /**
     * Fixed deadlines of the chosen rhythm (ADR 051), counted from the last import.
     *
     * @param int|null $observedCycleDays the derived cycle, kept as a plausibility hint
     */
    public function assessChosen(int $hospitalId, SubmissionRhythm $rhythm, \DateTimeImmutable $lastImport, \DateTimeImmutable $now, ?int $observedCycleDays): ImportCycleAssessment
    {
        $deadlines = $this->rhythmDeadlines[$rhythm->value] ?? self::RHYTHM_DEADLINES[$rhythm->value];

        return new ImportCycleAssessment(
            $hospitalId,
            $deadlines['expected_days'],
            $deadlines['delayed_after_days'],
            $deadlines['overdue_after_days'],
            $this->daysBetween($lastImport, $now),
            $rhythm,
            $observedCycleDays,
        );
    }

    /**
     * Median gap between the uploads in whole days, at least `floor_days`; null with fewer than `minimum_imports`.
     *
     * @param list<\DateTimeImmutable> $imports upload times, oldest first
     */
    public function observedCycleDays(array $imports): ?int
    {
        if (\count($imports) < max(2, $this->minimumImports)) {
            return null;
        }

        $gaps = [];
        $previous = null;
        foreach ($imports as $import) {
            if ($previous instanceof \DateTimeImmutable) {
                $gaps[] = (float) ($import->getTimestamp() - $previous->getTimestamp()) / self::SECONDS_PER_DAY;
            }

            $previous = $import;
        }

        return max((int) round($this->median($gaps)), $this->floorDays);
    }

    private function daysBetween(\DateTimeImmutable $last, \DateTimeImmutable $now): int
    {
        return max(0, (int) floor((float) ($now->getTimestamp() - $last->getTimestamp()) / self::SECONDS_PER_DAY));
    }

    /**
     * @param list<float> $values
     */
    private function median(array $values): float
    {
        sort($values);
        $count = \count($values);
        $upper = $values[intdiv($count, 2)] ?? 0.0;
        if (1 === $count % 2) {
            return $upper;
        }

        return (($values[intdiv($count, 2) - 1] ?? 0.0) + $upper) / 2.0;
    }
}
