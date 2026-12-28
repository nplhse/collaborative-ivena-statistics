<?php

declare(strict_types=1);

namespace App\Allocation\UI\Console\Command;

use App\Allocation\Application\FreeText\Referring\ReferringLinkReresolver;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Resolves all stored referring hospital term links again with the current catalog (ADR 054, section 7). Run it after
 * hospitals were added, renamed or moved; it needs no free text. Prints counts only.
 */
#[AsCommand(
    name: 'app:allocation:resolve-referring-terms',
    description: 'Resolve all referring hospital terms of the free text again with the current hospital catalog (ADR 054). Counts only.',
)]
final readonly class ResolveReferringTermsCommand
{
    public function __construct(
        private ReferringLinkReresolver $reresolver,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        ['links' => $links, 'changed' => $changed] = $this->reresolver->run();

        $io->success(\sprintf('Resolved %d referring term links again; %d changed.', $links, $changed));

        return Command::SUCCESS;
    }
}
