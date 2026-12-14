<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\UI\Console\Command;

use Cois\Plugin\EdVisit\Application\Catalog\MtsCatalogFirstSeenBackfill;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * One-time backfill of provisional MTS catalog entries from the codes already stored in `encounter` (ADR 032,
 * #1157). Safe to run again: codes that resolve create nothing. Prints codes only, never encounter data.
 */
#[AsCommand(
    name: 'app:encounter:mts-catalog:backfill-first-seen',
    description: 'Create provisional MTS catalog entries for stored encounter codes that resolve to nothing (ADR 032; preview unless --apply).',
)]
final readonly class BackfillMtsCatalogFirstSeenCommand
{
    public function __construct(
        private MtsCatalogFirstSeenBackfill $backfill,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Create the entries; without it the command changes nothing')]
        bool $apply = false,
    ): int {
        if (!$apply) {
            $io->note('Dry run: would create provisional MTS catalog entries for stored codes that resolve to nothing. Nothing was created. Re-run with --apply to create them.');

            return Command::SUCCESS;
        }

        $created = $this->backfill->run();

        $rows = [];
        foreach ($created as $kind => $codes) {
            foreach ($codes as $code) {
                $rows[] = [$kind, $code];
            }
        }

        if ([] === $rows) {
            $io->success('Every stored MTS code resolves; no entry was created.');

            return Command::SUCCESS;
        }

        $io->table(['Kind', 'Code'], $rows);
        $io->success(\sprintf('%d provisional MTS catalog entr%s created.', \count($rows), 1 === \count($rows) ? 'y' : 'ies'));

        return Command::SUCCESS;
    }
}
