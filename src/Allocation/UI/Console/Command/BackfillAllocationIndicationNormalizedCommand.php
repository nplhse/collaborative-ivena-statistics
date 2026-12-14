<?php

declare(strict_types=1);

namespace App\Allocation\UI\Console\Command;

use App\Allocation\Application\Indication\BackfillAllocationIndicationNormalizedService;
use App\Allocation\UI\Console\Input\BackfillAllocationIndicationNormalizedInput;
use App\Shared\Application\DateTime\DurationClockInterface;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:allocation:backfill-indications',
    description: 'Repair/sync indication_raw.normalized from target and copy normalized IDs onto allocations (optional projection rebuild; preview unless --apply). Not for routine use.',
)]
final readonly class BackfillAllocationIndicationNormalizedCommand
{
    private const int GC_EVERY_N_IMPORTS = 25;

    public function __construct(
        private BackfillAllocationIndicationNormalizedService $backfillService,
        private AllocationStatsProjectionRebuildInterface $projectionRebuilder,
        private DurationClockInterface $durations,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        OutputInterface $output,
        #[MapInput] BackfillAllocationIndicationNormalizedInput $input,
    ): int {
        $dryRun = !$input->apply;
        $syncRaw = !$input->skipRawSync;
        $backfillAllocations = !$input->skipAllocations;
        $rebuildProjection = $input->rebuildProjection;

        $io->title('Backfill allocation indication_normalized');

        if ($dryRun) {
            $io->note('Dry run: no rows will be written.');
        }

        $started = $this->durations->start();
        $result = $this->backfillService->run($dryRun, $syncRaw, $backfillAllocations);

        $io->table(
            ['Step', 'Rows'],
            [
                ['indication_raw.normalized_id ← target_id', (string) $result->rawNormalizedSyncedFromTarget],
                ['allocation.indication_normalized_id', (string) $result->allocationsPrimaryUpdated],
                ['allocation.secondary_indication_normalized_id', (string) $result->allocationsSecondaryUpdated],
            ],
        );

        if ($dryRun) {
            $io->success('Dry run finished. Re-run with --apply to write the changes.');

            return Command::SUCCESS;
        }

        if ($rebuildProjection) {
            $importIds = $this->backfillService->importIdsWithAllocations();
            if ([] === $importIds) {
                $io->warning('No allocations found; projection rebuild skipped.');
            } else {
                $io->section(sprintf('Rebuilding allocation_stats_projection for %d import(s)', \count($importIds)));
                $progress = new ProgressBar($output, \count($importIds));
                $progress->start();

                foreach ($importIds as $index => $importId) {
                    $this->projectionRebuilder->rebuildForImport($importId);
                    $progress->advance();

                    if (0 === (($index + 1) % self::GC_EVERY_N_IMPORTS)) {
                        gc_collect_cycles();
                    }
                }

                $progress->finish();
                $output->writeln('');
            }
        } else {
            $io->writeln('<comment>Projection not rebuilt. Use --rebuild-projection or <info>app:statistics:rebuild-projection --apply</info> so Top indications reflect the backfill.</comment>');
        }

        $io->success(sprintf('Backfill finished in %.2fs.', $this->durations->elapsedSeconds($started)));

        return Command::SUCCESS;
    }
}
