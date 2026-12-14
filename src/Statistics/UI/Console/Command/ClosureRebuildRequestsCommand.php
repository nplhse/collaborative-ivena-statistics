<?php

declare(strict_types=1);

namespace App\Statistics\UI\Console\Command;

use App\Shared\Application\DateTime\DurationClockInterface;
use App\Statistics\Application\Contract\ClosureRebuildRequestInterface;
use App\Statistics\Application\Contract\ClosureVolumeProjectionRebuildInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:statistics:closure-rebuild-requests',
    description: 'List unconsumed closure rebuild requests, re-queue failed ones or process open ones now (actions preview unless --apply).',
)]
final readonly class ClosureRebuildRequestsCommand
{
    public function __construct(
        private ClosureRebuildRequestInterface $requests,
        private ClosureVolumeProjectionRebuildInterface $rebuild,
        private DurationClockInterface $durations,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Limit to one hospital id (requests for all hospitals are included)')]
        ?int $hospital = null,
        #[Option(description: 'Return failed requests to the queue and schedule a rebuild')]
        bool $retryFailed = false,
        #[Option(description: 'Process the open requests now, as the worker does (incremental where they carry a range)')]
        bool $run = false,
        #[Option(description: 'Carry out --retry-failed and --run; without it they are only previewed')]
        bool $apply = false,
    ): int {
        $io->title('Closure rebuild requests');

        if (($retryFailed || $run) && !$apply) {
            $this->preview($io, $hospital, $retryFailed, $run);
        }

        if ($retryFailed && $apply) {
            $count = $this->requests->retryFailed($hospital);
            $io->success(sprintf('%d failed requests re-queued.', $count));
        }
        if ($run && $apply) {
            $started = $this->durations->start();
            $this->rebuild->consume(true, 'console');
            $io->success(sprintf('Open requests processed (%.1fs).', $this->durations->elapsedSeconds($started)));
            $steps = $this->rebuild->lastProfile();
            if ([] !== $steps) {
                $io->table(['Step', 'Seconds', 'Queries'], array_map(
                    static fn (string $step, array $profile): array => [$step, sprintf('%.1f', $profile['seconds']), $profile['queries']],
                    array_keys($steps),
                    array_values($steps),
                ));
            }
        }

        $rows = $this->requests->unconsumed($hospital);
        if ([] === $rows) {
            $io->success('No unconsumed requests.');

            return Command::SUCCESS;
        }

        $io->table(
            ['Id', 'Kind', 'Hospital', 'Range', 'Requested', 'State', 'Attempts', 'Last error'],
            array_map(static fn (array $row): array => [
                $row['id'],
                $row['kind'],
                $row['hospital_id'] ?? 'all',
                null === $row['range_from'] || null === $row['range_to'] ? 'whole hospital' : substr($row['range_from'], 0, 10).' – '.substr($row['range_to'], 0, 10),
                $row['requested_at'],
                match (true) {
                    null !== $row['failed_at'] => 'failed '.$row['failed_at'],
                    null !== $row['claimed_by'] => sprintf('claimed %s by %s', (string) $row['claimed_at'], $row['claimed_by']),
                    default => 'open',
                },
                $row['claim_attempts'],
                null === $row['last_error'] ? '' : mb_strimwidth($row['last_error'], 0, 80, '…'),
            ], $rows),
        );
        $io->note('A claimed request belongs to the running rebuild, or to a run that ended; the next rebuild claims it again.');
        if (!$retryFailed && [] !== array_filter($rows, static fn (array $row): bool => null !== $row['failed_at'])) {
            $io->note('Re-queue failed requests with --retry-failed --apply after fixing the cause.');
        }

        return Command::SUCCESS;
    }

    private function preview(SymfonyStyle $io, ?int $hospital, bool $retryFailed, bool $run): void
    {
        $rows = $this->requests->unconsumed($hospital);
        $failed = \count(array_filter($rows, static fn (array $row): bool => null !== $row['failed_at']));
        $open = \count($rows) - $failed;
        $planned = [];
        if ($retryFailed) {
            $planned[] = sprintf('re-queue %d failed request(s)', $failed);
        }
        if ($run) {
            $planned[] = sprintf('process the %d open or claimed request(s) now (after a re-queue also the re-queued ones)', $open);
        }

        $io->note(sprintf('Dry run: would %s. Nothing was changed. Re-run with --apply to do it.', implode(' and ', $planned)));
    }
}
