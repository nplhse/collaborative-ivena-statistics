<?php

declare(strict_types=1);

namespace App\Install\UI\Console;

use App\Install\Infrastructure\Query\ExistingInstallationQuery;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The one check before a command deletes everything in the database (ADR 061).
 */
final readonly class DatabaseResetApproval
{
    private const array ALLOWED_ENVIRONMENTS = ['dev', 'demo'];

    public function __construct(
        private ExistingInstallationQuery $installation,
        private Connection $connection,
        #[Autowire(param: 'kernel.environment')]
        private string $environment,
    ) {
    }

    /**
     * @param bool $approved replaces only the question, never the checks
     */
    public function isGranted(SymfonyStyle $io, bool $approved): bool
    {
        if (!\in_array($this->environment, self::ALLOWED_ENVIRONMENTS, true)) {
            $io->error(sprintf('This deletes the whole database and only runs with APP_ENV=%s, not with APP_ENV=%s. For an empty installation use "composer setup-instance".', implode(' or ', self::ALLOWED_ENVIRONMENTS), $this->environment));

            return false;
        }

        if (!$this->installation->exists()) {
            return true;
        }

        $database = (string) $this->connection->getDatabase();
        if ($this->installation->hasProtectedImports()) {
            $io->error(sprintf('The database "%s" (APP_ENV=%s) holds imports that are not synthetic. Nothing was changed. Use another database, or drop this one yourself with "doctrine:database:drop --force".', $database, $this->environment));

            return false;
        }

        $io->warning(sprintf('The database "%s" (APP_ENV=%s) already holds an installation. Everything in it is deleted, including the users.', $database, $this->environment));
        if ($approved || $io->confirm('Delete the data?', false)) {
            return true;
        }

        $io->note('Nothing was changed. Without a terminal, use --replace-data to approve.');

        return false;
    }
}
