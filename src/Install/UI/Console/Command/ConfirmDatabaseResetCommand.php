<?php

declare(strict_types=1);

namespace App\Install\UI\Console\Command;

use App\Install\UI\Console\DatabaseResetApproval;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * First step of `make purge` and `make reset`. A failure stops them before they delete anything.
 */
#[AsCommand(
    name: 'app:database:confirm-reset',
    description: 'Check the database and ask before everything in it is deleted; changes nothing itself.',
)]
final readonly class ConfirmDatabaseResetCommand
{
    public function __construct(
        private DatabaseResetApproval $approval,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Approve without a question; the checks still run')]
        bool $replaceData = false,
    ): int {
        return $this->approval->isGranted($io, $replaceData) ? Command::SUCCESS : Command::FAILURE;
    }
}
