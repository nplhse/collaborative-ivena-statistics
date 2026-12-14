<?php

declare(strict_types=1);

namespace App\Feedback\UI\Console\Command;

use App\Feedback\Application\Contract\FeedbackQuarantineSummaryInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sends the feedback quarantine summary now, like the weekly scheduler job (issue #964).
 */
#[AsCommand(
    name: 'app:feedback:quarantine-summary',
    description: 'Send the summary of feedback quarantined since the last summary now (preview unless --apply).',
)]
final readonly class SendFeedbackQuarantineSummaryCommand
{
    public function __construct(
        private FeedbackQuarantineSummaryInterface $summary,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Send the summary; without it the command only shows how many entries it would report')]
        bool $apply = false,
    ): int {
        if (!$apply) {
            $io->writeln(\sprintf('Entries waiting for the summary: %d', $this->summary->countPending()));
            $io->note('Dry run: no summary was sent. Re-run with --apply to send it.');

            return Command::SUCCESS;
        }

        $reported = $this->summary->send();
        if (0 === $reported) {
            $io->success('Nothing new in quarantine; no summary sent.');
        } else {
            $io->success(\sprintf('Summary sent for %d quarantined %s.', $reported, 1 === $reported ? 'entry' : 'entries'));
        }

        return Command::SUCCESS;
    }
}
