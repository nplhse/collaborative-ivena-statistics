<?php

declare(strict_types=1);

namespace App\Statistics\UI\Console\Command;

use App\Shared\Application\DateTime\DurationClockInterface;
use App\Statistics\Application\Contract\ClosureVolumeProjectionRebuildInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:statistics:rebuild-closure-volume-projection',
    description: 'Rebuild the closure volume projection from closures and allocation statistics (preview unless --apply).',
)]
final readonly class RebuildClosureVolumeProjectionCommand
{
    public function __construct(
        private ClosureVolumeProjectionRebuildInterface $rebuilder,
        private DurationClockInterface $durations,
    ) {
    }

    /**
     * @param list<string> $hospital
     */
    public function __invoke(
        SymfonyStyle $io,
        OutputInterface $output,
        #[Option(description: 'Rebuild only these hospital ids (repeatable)')]
        array $hospital = [],
        #[Option(description: 'Reference window for comparison runs: symmetric (configured default) or backward (all weeks before the event)')]
        ?string $referenceWindow = null,
        #[Option(description: 'Rebuild the projection; without it the command only shows the scope it would rebuild')]
        bool $apply = false,
    ): int {
        $hospitalIds = [] === $hospital ? null : array_values(array_unique(array_map(intval(...), $hospital)));
        if (!$apply) {
            $io->note(sprintf(
                'Dry run: would rebuild the closure analysis and closure_volume_hour for %s%s. Nothing was changed. Re-run with --apply to rebuild.',
                null === $hospitalIds ? 'every hospital' : 'hospital(s) '.implode(', ', $hospitalIds),
                null === $referenceWindow ? '' : sprintf(' with the %s reference window', $referenceWindow),
            ));

            return Command::SUCCESS;
        }

        $io->title('Rebuilding closure volume projection');
        if (null !== $referenceWindow) {
            $io->note(sprintf('Reference window: %s.', $referenceWindow));
        }
        $started = $this->durations->start();
        $progress = new ProgressBar($output);
        $progress->setFormat(' %current%/%max% events [%bar%] %percent:3s%% %elapsed:6s%/%estimated:-6s%');
        $currentPass = 0;

        try {
            $hospitals = $this->rebuilder->rebuild(function (int $done, int $total, int $pass) use ($progress, $output, $io, &$currentPass): void {
                if ($pass !== $currentPass) {
                    if (0 !== $currentPass) {
                        $progress->finish();
                        $output->writeln('');
                        $io->note(sprintf('Pass %d: rebuild requests arrived during pass %d, rebuilding %d events again.', $pass, $currentPass, $total));
                    }
                    $progress->start(max(1, $total));
                    $currentPass = $pass;
                }
                $progress->setProgress(min($done, max(1, $total)));
            }, $hospitalIds, $referenceWindow);
        } catch (\Throwable $exception) {
            $progress->finish();
            $output->writeln('');
            $io->error(sprintf('Closure volume projection rebuild failed: %s', $exception->getMessage()));

            return Command::FAILURE;
        }

        $progress->finish();
        $output->writeln('');
        $io->success(sprintf(
            'Closure volume projection rebuilt for %d hospitals (%.2fs, partition peak %d bytes, process peak %.1f MB).',
            $hospitals,
            $this->durations->elapsedSeconds($started),
            $this->rebuilder->maxPartitionBytes(),
            memory_get_peak_usage(true) / 1048576,
        ));
        $steps = $this->rebuilder->lastProfile();
        if ([] !== $steps) {
            $io->table(['Step', 'Seconds', 'Queries'], array_map(
                static fn (string $step, array $profile): array => [$step, sprintf('%.1f', $profile['seconds']), $profile['queries']],
                array_keys($steps),
                array_values($steps),
            ));
        }

        return Command::SUCCESS;
    }
}
