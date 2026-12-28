<?php

declare(strict_types=1);

namespace App\Statistics\UI\Console\Command;

use App\Allocation\Infrastructure\Query\AllocationImportIdsQuery;
use App\Shared\Application\DateTime\DurationClockInterface;
use App\Statistics\Application\Contract\AllocationProjectionRunTelemetryInterface;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\Contract\MaterializedViewRefresherInterface;
use App\Statistics\Application\Message\WarmBenchmarkingCache;
use App\Statistics\Application\Message\WarmCaseFlowCache;
use App\Statistics\Application\Message\WarmPublicViewsCache;
use App\Statistics\Infrastructure\MaterializedView\StatisticsMaterializedViewGroups;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(
    name: 'app:statistics:rebuild-projection',
    description: 'Rebuild allocation_stats_projection from existing allocations (preview unless --apply).',
)]
final readonly class RebuildAllocationStatsProjectionCommand
{
    private const int GC_EVERY_N_IMPORTS = 25;

    public function __construct(
        private AllocationImportIdsQuery $importIds,
        private AllocationStatsProjectionRebuildInterface $rebuilder,
        private MaterializedViewRefresherInterface $materializedViewRefresher,
        private AllocationProjectionRunTelemetryInterface $telemetry,
        private DurationClockInterface $durations,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        OutputInterface $output,
        #[Option(description: 'Truncate and rebuild the projection; without it the command only counts the imports it would rebuild')]
        bool $apply = false,
    ): int {
        if (!$apply) {
            $io->note(sprintf(
                'Dry run: would truncate allocation_stats_projection, rebuild it from %d import(s) with allocations and refresh the overview materialized views. Nothing was changed. Re-run with --apply to rebuild.',
                \count($this->importIds->importIdsWithAllocations()),
            ));

            return Command::SUCCESS;
        }

        $io->title('Rebuilding allocation_stats_projection');

        $started = $this->durations->start();
        $this->telemetry->begin(null, 'console');

        try {
            $this->telemetry->measure('projection.truncate', $this->rebuilder->truncate(...));
            $io->writeln('<info>Projection table truncated.</info>');

            $importIds = $this->importIds->importIdsWithAllocations();
            if ([] === $importIds) {
                $io->writeln('<info>No allocations found. Refreshing materialized views for empty projection.</info>');
                $this->refreshOverviewMaterializedViews($io);
                $this->telemetry->end();

                $io->success('Projection table remains empty. Materialized views refreshed.');

                return Command::SUCCESS;
            }

            $progress = new ProgressBar($output, \count($importIds));
            $progress->start();

            $this->telemetry->measure('projection.rebuild_imports', function () use ($importIds, $progress): void {
                foreach ($importIds as $index => $importId) {
                    $this->telemetry->rebuilt($this->rebuilder->rebuildForImport($importId));
                    $progress->advance();

                    if (0 === (($index + 1) % self::GC_EVERY_N_IMPORTS)) {
                        gc_collect_cycles();
                    }
                }
            }, ['imports' => \count($importIds)]);

            $progress->finish();
            $output->writeln('');

            $io->section('Refreshing materialized views');
            if ($this->refreshOverviewMaterializedViews($io)) {
                $this->telemetry->end(new \RuntimeException('Some materialized view refreshes failed.'));
                $io->warning('Projection rebuild completed but some materialized view refreshes failed.');

                return Command::FAILURE;
            }
        } catch (\Throwable $e) {
            $this->telemetry->end($e);
            $io->error(sprintf('Projection rebuild failed: %s', $e->getMessage()));

            return Command::FAILURE;
        }
        $this->telemetry->end();
        // Warm the default views for the new projection in the worker (#2327, #2346, #3205).
        $this->messageBus->dispatch(new WarmBenchmarkingCache());
        $this->messageBus->dispatch(new WarmCaseFlowCache());
        $this->messageBus->dispatch(new WarmPublicViewsCache());

        $durationSeconds = $this->durations->elapsedSeconds($started);
        $io->success(sprintf(
            'Projection rebuild finished. Imports processed: %d (%.2fs).',
            \count($importIds),
            $durationSeconds,
        ));

        return Command::SUCCESS;
    }

    private function refreshOverviewMaterializedViews(SymfonyStyle $io): bool
    {
        $failed = false;
        $results = $this->telemetry->measure(
            'projection.mv_refresh',
            fn (): array => $this->materializedViewRefresher->refresh([StatisticsMaterializedViewGroups::OVERVIEW]),
            ['groups' => 1],
        );
        $this->telemetry->materializedViewsRefreshed();
        foreach ($results as $refreshResult) {
            if ($refreshResult['success']) {
                $io->success($refreshResult['message']);
            } else {
                $failed = true;
                $io->error($refreshResult['message']);
            }
        }

        return $failed;
    }
}
