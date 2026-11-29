<?php

declare(strict_types=1);

namespace App\Import\Application\Cycle;

use App\Import\Application\Contracts\ImportCycleReaderInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Upload cycles of all participating hospitals with enough history (#770), for the daily check and the admin list.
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
        foreach ($this->reader->completedAllocationImports($now->modify(\sprintf('-%d months', $this->historyMonths))) as $hospitalId => $imports) {
            $assessment = $this->policy->assess($hospitalId, $imports, $now);
            if ($assessment instanceof ImportCycleAssessment) {
                $this->assessments[$hospitalId] = $assessment;
            }
        }

        return $this->assessments;
    }

    /**
     * Null when the hospital does not take part or has too few imports for a usual cycle.
     */
    public function assessment(int $hospitalId): ?ImportCycleAssessment
    {
        return $this->assessments()[$hospitalId] ?? null;
    }
}
