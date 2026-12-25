<?php

declare(strict_types=1);

namespace App\Install\UI\Console\Command;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * First step of `composer setup-dev` and `composer setup-demo` (composer.json). A failure stops the Composer script
 * before it changes anything.
 */
#[AsCommand(
    name: 'app:install:confirm-sample-data',
    description: 'Check the environment and ask before sample data replaces an existing installation.',
)]
final readonly class ConfirmSampleDataCommand
{
    public function __construct(
        private Connection $connection,
        #[Autowire(param: 'kernel.environment')]
        private string $kernelEnvironment,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'The environment that gets the sample data: dev or demo')]
        string $environment,
    ): int {
        if ($environment !== $this->kernelEnvironment) {
            $io->error(sprintf('This needs APP_ENV=%s, but the application runs with APP_ENV=%s. Set APP_ENV in .env.local. For an empty installation use "composer setup-instance".', $environment, $this->kernelEnvironment));

            return Command::FAILURE;
        }

        if (!$this->holdsAnInstallation()) {
            return Command::SUCCESS;
        }

        $io->warning(sprintf('The database "%s" (APP_ENV=%s) already holds an installation. The sample data replaces everything in it, including the users.', (string) $this->connection->getDatabase(), $environment));
        if ($io->confirm('Replace the data?', false)) {
            return Command::SUCCESS;
        }

        $io->note('Nothing was changed.');

        return Command::FAILURE;
    }

    /**
     * A missing database counts as a first installation. Wrong credentials do too: the next step, which creates the
     * database, reports them.
     */
    private function holdsAnInstallation(): bool
    {
        try {
            return $this->connection->createSchemaManager()->tablesExist(['doctrine_migration_versions']);
        } catch (ConnectionException) {
            return false;
        }
    }
}
