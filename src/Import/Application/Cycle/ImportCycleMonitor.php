<?php

declare(strict_types=1);

namespace App\Import\Application\Cycle;

use App\Import\Application\Contracts\ImportCycleReaderInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Upload cycles of all participating hospitals with a chosen rhythm or enough history (#770, #2101), for the daily
 * check, the admin list and the admin dashboard.
 */
final class ImportCycleMonitor
{
    /** @var array<int, ImportCycleAssessment>|null */
    private ?array $assessments = null;

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private readonly ImportCycleReaderInterface $reader,
        private readonly ImportCyclePolicy $policy,
        private readonly ClockInterface $clock,
        #[Autowire(param: 'app.import.cycle.history_months')]
        private readonly int $historyMonths = 12,
    ) {
    }

    /**
     * Loaded once per instance; the admin list asks for every row of a page.
     *
     * @return array<int, ImportCycleAssessment> hospital id => assessment
     */
    public function assessments(): array
    {
        if (null !== $this->assessments) {
            return $this->assessments;
        }

        $now = $this->clock->now();
        $this->assessments = [];
        $history = $this->reader->completedAllocationImports($now->modify(\sprintf('-%d months', $this->historyMonths)));

        // A chosen rhythm replaces the derived cycle; the derived one stays as the observed hint (ADR 050).
        $chosen = $this->reader->chosenRhythms();
        foreach ($chosen as $hospitalId => ['rhythm' => $rhythm, 'lastImport' => $lastImport]) {
            if ($lastImport instanceof \DateTimeImmutable) {
                $observed = isset($history[$hospitalId]) ? $this->policy->observedCycleDays($history[$hospitalId]) : null;
                $this->assessments[$hospitalId] = $this->policy->assessChosen($hospitalId, $rhythm, $lastImport, $now, $observed);
            }
        }

        foreach ($history as $hospitalId => $imports) {
            if (isset($chosen[$hospitalId])) {
                continue;
            }

            $assessment = $this->policy->assess($hospitalId, $imports, $now);
            if ($assessment instanceof ImportCycleAssessment) {
                $this->assessments[$hospitalId] = $assessment;
            }
        }

        ksort($this->assessments);

        return $this->assessments;
    }

    /**
     * Null when the hospital does not take part, has a chosen rhythm but no import yet, or has no chosen rhythm and too
     * few imports for a usual cycle.
     */
    public function assessment(int $hospitalId): ?ImportCycleAssessment
    {
        return $this->assessments()[$hospitalId] ?? null;
    }
}
