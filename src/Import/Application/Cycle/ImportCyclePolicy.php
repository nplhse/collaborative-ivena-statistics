<?php

declare(strict_types=1);

namespace App\Import\Application\Cycle;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Derives a hospital's usual upload cycle from its own history (#770): the median gap between its completed
 * allocation imports, at least `floor_days`. The next import is delayed after `delay_factor` cycles and overdue
 * (late) after `factor` cycles, at least `minimum_days`. Hospitals with fewer than `minimum_imports` imports in the history window are not judged.
 */
final readonly class ImportCyclePolicy
{
    private const float SECONDS_PER_DAY = 86_400.0;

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
    ) {
    }

    /**
     * @param non-empty-list<\DateTimeImmutable> $imports upload times, oldest first
     */
    public function assess(int $hospitalId, array $imports, \DateTimeImmutable $now): ?ImportCycleAssessment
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

        $cycle = max((int) round($this->median($gaps)), $this->floorDays);
        $last = max($imports);
        $overdueAfter = max($this->factor * $cycle, $this->minimumDays);

        return new ImportCycleAssessment(
            $hospitalId,
            $cycle,
            min((int) floor($this->delayFactor * (float) $cycle), $overdueAfter),
            $overdueAfter,
            max(0, (int) floor((float) ($now->getTimestamp() - $last->getTimestamp()) / self::SECONDS_PER_DAY)),
        );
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
