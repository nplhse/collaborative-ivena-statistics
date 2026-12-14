<?php

declare(strict_types=1);

namespace App\Research\UI\Console\Command;

use App\Research\Infrastructure\Export\ExportConnection;
use App\Research\Infrastructure\Export\ExportGrants;
use Doctrine\DBAL\Exception as DbalException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Limits the export role of data extract requests to the allowlist with column privileges (#1636, ADR 049). Deployer
 * runs it after the migrations; locally `make db-readonly-role` runs it for app_ro. The role is the user of
 * RESEARCH_DATABASE_URL; the command runs as the application user, which owns the tables.
 *
 * @psalm-suppress UnusedClass Registered through #[AsCommand].
 */
#[AsCommand(
    name: 'app:research:grant-export-access',
    description: 'Grant the export role of data extract requests SELECT on the allowlisted columns only, and revoke everything else (preview unless --apply).',
)]
final readonly class GrantExportAccessCommand
{
    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(
        private ExportConnection $exportConnection,
        private ExportGrants $exportGrants,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Run the statements; without it the command only lists them')]
        bool $apply = false,
    ): int {
        $role = $this->exportConnection->role();
        if (null === $role) {
            $io->note('RESEARCH_DATABASE_URL is not set: data extract exports are disabled, nothing to grant.');

            return Command::SUCCESS;
        }

        try {
            $statements = $apply ? $this->exportGrants->apply($role) : $this->exportGrants->plan($role);
        } catch (\RuntimeException|DbalException $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }

        if (!$apply) {
            $io->listing($statements);
            $io->note(\sprintf('Dry run: %d statements for role "%s", nothing changed. Re-run with --apply to run them.', \count($statements), $role));

            return Command::SUCCESS;
        }

        $io->success(\sprintf('Export role "%s" limited to the allowlist (%d statements).', $role, \count($statements)));

        return Command::SUCCESS;
    }
}
