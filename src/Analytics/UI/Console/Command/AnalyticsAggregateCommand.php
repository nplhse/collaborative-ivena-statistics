<?php

declare(strict_types=1);

namespace App\Analytics\UI\Console\Command;

use App\Analytics\Application\Service\AnalyticsDailyAggregationService;
use App\Analytics\Application\Service\AnalyticsRawRetentionService;
use App\Analytics\Domain\AnalyticsCalendar;
use App\Analytics\UI\Console\Input\AnalyticsAggregateInput;
use App\Shared\UI\Console\Input\DayRange;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:analytics:aggregate',
    description: 'Aggregate completed analytics days into daily statistics and purge expired raw events (idempotent per day; preview unless --apply).',
)]
final readonly class AnalyticsAggregateCommand
{
    public function __construct(
        private AnalyticsDailyAggregationService $aggregationService,
        private AnalyticsRawRetentionService $retentionService,
    ) {
    }

    private const int DEFAULT_DAYS = 1;

    public function __invoke(
        SymfonyStyle $io,
        #[MapInput] AnalyticsAggregateInput $input,
    ): int {
        if ($input->cleanupOnly && (null !== $input->from || null !== $input->to || null !== $input->days)) {
            $io->error('The --cleanup-only option cannot be combined with --from, --to or --days.');

            return Command::INVALID;
        }

        if ($input->cleanupOnly && $input->noCleanup) {
            $io->error('The --cleanup-only and --no-cleanup options cannot be combined.');

            return Command::INVALID;
        }

        $range = null;
        if (!$input->cleanupOnly) {
            try {
                $range = DayRange::fromOptions($input->from, $input->to, $input->days, self::DEFAULT_DAYS, AnalyticsCalendar::yesterday());
            } catch (\InvalidArgumentException $exception) {
                $io->error($exception->getMessage());

                return Command::INVALID;
            }
        }

        try {
            if ($range instanceof DayRange) {
                if ($input->apply) {
                    $this->aggregateDates($io, $range);
                } else {
                    $io->note(sprintf('Dry run: would aggregate %d day(s) (%s) into daily statistics, replacing their rows.', $range->count(), $range->label()));
                }
            }

            if (!$input->noCleanup) {
                $this->runCleanup($io, !$input->apply);
            }
        } catch (\Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        if (!$input->apply) {
            $io->note('Nothing was written or deleted. Re-run with --apply to aggregate and clean up.');
        }

        return Command::SUCCESS;
    }

    private function aggregateDates(SymfonyStyle $io, DayRange $range): void
    {
        $totalRows = 0;
        $totalRequests = 0;
        $daysWithData = 0;
        $daysKept = 0;
        $daysWithoutAccessCounts = 0;

        foreach ($range->days as $aggregationDate) {
            $result = $this->aggregationService->aggregateForDate($aggregationDate);
            if ($result->keptExisting) {
                ++$daysKept;
            }
            if ($result->unclassifiedRequests > 0) {
                ++$daysWithoutAccessCounts;
            }
            $totalRows += $result->aggregateRowsWritten;
            $totalRequests += $result->rawRequestCount;
            if ($result->rawRequestCount > 0) {
                ++$daysWithData;
            }
        }

        $summary = sprintf(
            'Analytics aggregation finished: %d aggregate row(s) written from %d request(s); %d of %d day(s) with data (%s).',
            $totalRows,
            $totalRequests,
            $daysWithData,
            $range->count(),
            $range->label(),
        );

        if ($daysWithoutAccessCounts > 0) {
            $summary .= sprintf(' %d day(s) have requests recorded before the counted-access flag existed and got no access counts.', $daysWithoutAccessCounts);
        }

        if ($daysKept > 0) {
            $summary .= sprintf(' %d already aggregated day(s) without raw rows kept unchanged.', $daysKept);
        }

        if (0 === $totalRequests && 0 === $daysKept) {
            $summary .= ' No raw analytics rows in the selected period.';
        }

        $io->success($summary);
    }

    private function runCleanup(SymfonyStyle $io, bool $dryRun): void
    {
        $result = $this->retentionService->purgeExpiredRaw($dryRun);
        $verb = $dryRun ? 'would delete' : 'deleted';
        $dateCount = \count($result->datesCleaned);
        $message = sprintf(
            'Raw retention %s %d request(s) across %d aggregated day(s) older than %d day(s).',
            $verb,
            $result->requestsDeleted,
            $dateCount,
            $this->retentionService->retentionDays(),
        );

        if ($dryRun) {
            $io->note($message);

            return;
        }

        $io->success($message);
    }
}
