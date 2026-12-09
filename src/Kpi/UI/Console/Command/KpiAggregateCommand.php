<?php

declare(strict_types=1);

namespace App\Kpi\UI\Console\Command;

use App\Kpi\Application\Service\KpiAggregationService;
use App\Kpi\UI\Console\Input\KpiAggregateInput;
use App\Shared\UI\Console\Input\DayRange;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:kpi:aggregate',
    description: 'Aggregate daily KPI metrics from import data into kpi_daily (idempotent per day; preview unless --apply).',
)]
final readonly class KpiAggregateCommand
{
    private const string TIMEZONE = 'Europe/Berlin';

    private const int DEFAULT_DAYS = 30;

    public function __construct(
        private KpiAggregationService $aggregationService,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[MapInput] KpiAggregateInput $input,
    ): int {
        $yesterday = $this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE))->modify('yesterday');

        try {
            $range = DayRange::fromOptions($input->from, $input->to, $input->days, self::DEFAULT_DAYS, $yesterday);
        } catch (\InvalidArgumentException $exception) {
            $io->error($exception->getMessage());

            return Command::INVALID;
        }

        if (!$input->apply) {
            $io->note(sprintf(
                'Dry run: would aggregate %d day(s) (%s) into kpi_daily, replacing their rows. Nothing was written. Re-run with --apply to aggregate.',
                $range->count(),
                $range->label(),
            ));

            return Command::SUCCESS;
        }

        $totalRows = 0;
        $daysWithData = 0;

        foreach ($range->days as $aggregationDate) {
            try {
                $count = $this->aggregationService->aggregateForDate($aggregationDate);
            } catch (\Throwable $exception) {
                $io->error(sprintf('Aggregation of %s failed: %s', $aggregationDate->format('Y-m-d'), $exception->getMessage()));

                return Command::FAILURE;
            }

            $totalRows += $count;
            if ($count > 0) {
                ++$daysWithData;
            }
        }

        $summary = sprintf(
            'KPI aggregation finished: %d row(s) written, %d of %d day(s) with data (%s).',
            $totalRows,
            $daysWithData,
            $range->count(),
            $range->label(),
        );

        if (0 === $totalRows) {
            $summary .= ' No rows written — only final imports count; Pending/Running are excluded.';
        }

        $io->success($summary);

        return Command::SUCCESS;
    }
}
