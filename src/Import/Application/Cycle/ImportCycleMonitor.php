<?php

declare(strict_types=1);

namespace App\Import\Application\Cycle;

use App\Import\Application\Contracts\ImportCycleReaderInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Upload cycles of all participating hospitals with a chosen rhythm or enough history (#770, #2101), for the daily
 * check, the admin list and the admin dashboard.
 */
final class ImportCycleMonitor implements ResetInterface
{
    /** @var array<int, ImportCycleAssessment>|null */
    private ?array $assessments = null;

    public function __construct(
        private readonly ImportCycleReaderInterface $reader,
        private readonly ImportCyclePolicy $policy,
        private readonly ClockInterface $clock,
        #[Autowire(param: 'app.import.cycle.history_months')]
        private readonly int $historyMonths = 12,
    ) {
    }

    #[\Override]
    public function reset(): void
    {
        $this->assessments = null;
    }

    /**
     * Loaded once per request or message; the admin list asks for every row of a page.
     *
     * @return array<int, ImportCycleAssessment> hospital id => assessment
     */
    public function assessments(): array
    {
        if (null !== $this->assessments) {
            return $this->assessments;
        }

        $this->assessments = $this->assess($this->clock->now(), null);

        return $this->assessments;
    }

    /**
     * The assessments as they were at `$asOf`, from the imports uploaded before it (#2656). The chosen rhythm has no
     * history, so today's rhythm is used for past days. Not cached.
     *
     * @return array<int, ImportCycleAssessment> hospital id => assessment
     */
    public function assessmentsAsOf(\DateTimeImmutable $asOf): array
    {
        return $this->assess($asOf, $asOf);
    }

    /**
     * Participating hospitals with a completed or partial allocation import uploaded from `$from` up to `$toExclusive`.
     *
     * @return list<int>
     */
    public function hospitalsWithImportBetween(\DateTimeImmutable $from, \DateTimeImmutable $toExclusive): array
    {
        return array_keys($this->reader->completedAllocationImports($from, $toExclusive));
    }

    /**
     * @return array<int, ImportCycleAssessment> hospital id => assessment
     */
    private function assess(\DateTimeImmutable $now, ?\DateTimeImmutable $until): array
    {
        $assessments = [];
        $history = $this->reader->completedAllocationImports($now->modify(\sprintf('-%d months', $this->historyMonths)), $until);

        // A chosen rhythm replaces the derived cycle; the derived one stays as the observed hint (ADR 051).
        $chosen = $this->reader->chosenRhythms($until);
        foreach ($chosen as $hospitalId => ['rhythm' => $rhythm, 'lastImport' => $lastImport]) {
            if ($lastImport instanceof \DateTimeImmutable) {
                $observed = isset($history[$hospitalId]) ? $this->policy->observedCycleDays($history[$hospitalId]) : null;
                $assessments[$hospitalId] = $this->policy->assessChosen($hospitalId, $rhythm, $lastImport, $now, $observed);
            }
        }

        foreach ($history as $hospitalId => $imports) {
            if (isset($chosen[$hospitalId])) {
                continue;
            }

            $assessment = $this->policy->assess($hospitalId, $imports, $now);
            if ($assessment instanceof ImportCycleAssessment) {
                $assessments[$hospitalId] = $assessment;
            }
        }

        ksort($assessments);

        return $assessments;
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
