<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\UI\Console;

use App\Statistics\AnalysisExplorer\Application\ExplorerSystemViewSeeder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:statistics:explorer-views:sync',
    description: 'Insert or update system demo views for Analysis Explorer V2 (preview unless --apply).',
)]
final readonly class ExplorerSystemViewSyncCommand
{
    public function __construct(
        private ExplorerSystemViewSeeder $seeder,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Save the system views; without it the command only counts what it would create or update')]
        bool $apply = false,
    ): int {
        $io->title('Sync Analysis Explorer system views');

        $result = $this->seeder->sync(dryRun: !$apply);

        $io->table(
            ['Action', 'Count'],
            [
                ['Created', (string) $result->created],
                ['Updated', (string) $result->updated],
                ['Skipped', (string) $result->skipped],
            ],
        );

        if (!$apply) {
            $io->note($result->hasChanges()
                ? 'Dry run: the counts show what would be created or updated. Nothing was saved. Re-run with --apply to sync.'
                : 'Dry run: nothing to do — all system views are up to date.');

            return Command::SUCCESS;
        }

        $io->success($result->hasChanges()
            ? 'Explorer system views synced.'
            : 'Nothing to do — all system views are up to date.');

        return Command::SUCCESS;
    }
}
