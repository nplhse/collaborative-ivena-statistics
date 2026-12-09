<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Review;

use Cois\Plugin\EdVisit\Application\Contract\MatchReviewReaderInterface;
use Psr\Clock\ClockInterface;

/**
 * Rows of the data pool table on the entry page of the match review (#1402): per hospital the period its
 * worklist opens with (the month of its latest ED visit, else the current month) and the counts of the review
 * overview for that period. The counts come from the same summary as the overview page, so both show the same
 * numbers.
 */
final readonly class ReviewPool
{
    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private MatchReviewReaderInterface $review,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<int, string> $hospitals name by id
     *
     * @return list<array{
     *     id: int, name: string, latest_visit: ?\DateTimeImmutable, period_from: \DateTimeImmutable,
     *     allocations: int, automatic: int, confirmed: int, proposed: int, conflicts: int, no_proposal: int,
     *     linked: int, open: int, linked_share: ?float, visits_unlinked: int
     * }>
     */
    public function rows(array $hospitals): array
    {
        $rows = [];
        foreach ($hospitals as $id => $name) {
            $latest = $this->review->latestVisitDay($id);
            $period = ReviewPeriod::monthOf($latest ?? $this->clock->now());
            $summary = $this->review->summary($id, $period);
            $rows[] = [
                'id' => $id,
                'name' => $name,
                'latest_visit' => $latest,
                'period_from' => $period->from,
                'allocations' => $summary['allocations'],
                'automatic' => $summary['automatic'],
                'confirmed' => $summary['confirmed'],
                'proposed' => $summary['proposed'],
                'conflicts' => $summary['conflicts'],
                'no_proposal' => $summary['no_proposal'],
                'linked' => $summary['allocations'] - $summary['proposed'] - $summary['no_proposal'],
                'open' => $summary['proposed'] + $summary['no_proposal'],
                'linked_share' => $summary['allocations'] > 0 ? ($summary['allocations'] - $summary['proposed'] - $summary['no_proposal']) / $summary['allocations'] : null,
                'visits_unlinked' => $summary['visits_total'] - $summary['visits_linked'],
            ];
        }

        return $rows;
    }
}
