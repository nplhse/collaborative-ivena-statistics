<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\UI\Console\Command;

use App\Shared\UI\Console\Input\DayRange;
use Cois\Plugin\EdVisit\Application\Contract\EncounterMatcherInterface;
use Cois\Plugin\EdVisit\Application\Matching\MatchScope;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Runs the matcher for the allocations of one hospital in a period (ADR 030, #1053), for example after
 * changing the thresholds or for synthetic data loaded without import. Existing links and manual
 * decisions stay; only open proposals of the period are recomputed. Prints counts only.
 */
#[AsCommand(
    name: 'app:encounter:match',
    description: 'Link ED visits with the IVENA allocations of a hospital and period (production matcher; preview unless --apply); existing links and decisions stay.',
)]
final readonly class MatchEncountersCommand
{
    public function __construct(
        private EncounterMatcherInterface $matcher,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Hospital id')]
        int $hospital = 0,
        #[Option(description: 'First arrival day of the allocations (YYYY-MM-DD)')]
        string $from = '',
        #[Option(description: 'Last arrival day of the allocations (YYYY-MM-DD, inclusive), default: yesterday')]
        string $to = '',
        #[Option(description: 'Link the visits; without it the command only checks the options and names the scope')]
        bool $apply = false,
    ): int {
        if ($hospital < 1 || '' === trim($from)) {
            $io->error('Pass --hospital=<id> and --from=YYYY-MM-DD, optionally --to=YYYY-MM-DD (default: yesterday).');

            return Command::INVALID;
        }

        try {
            $range = DayRange::fromOptions($from, $to, null, 1, Clock::get()->now()->modify('yesterday'));
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        }
        $first = $range->first();
        $last = $range->last();

        if (!$apply) {
            $io->note(\sprintf('Dry run: would match hospital %d from %s to %s. Nothing was linked. Re-run with --apply to match.', $hospital, $first->format('Y-m-d'), $last->format('Y-m-d')));

            return Command::SUCCESS;
        }

        $result = $this->matcher->run(MatchScope::forPeriod($hospital, $first, $last));

        $io->table(['Allocations', 'Candidate visits', 'New automatic links', 'Open proposals', 'Of these in conflict', 'Decided by the plausibility bonus'], [[
            $result->allocations,
            $result->encounters,
            $result->autoAccepted,
            $result->proposed,
            $result->conflicts,
            $result->plausibilityDecisive,
        ]]);
        $io->success(sprintf('Matched hospital %d from %s to %s.', $hospital, $first->format('Y-m-d'), $last->format('Y-m-d')));

        return Command::SUCCESS;
    }
}
