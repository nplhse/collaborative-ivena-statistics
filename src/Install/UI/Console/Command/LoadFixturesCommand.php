<?php

declare(strict_types=1);

namespace App\Install\UI\Console\Command;

use App\Install\UI\Console\DatabaseResetApproval;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'app:fixtures:load',
    description: 'Create the database if it is missing and replace its content with sample data, including the statistics.',
)]
final readonly class LoadFixturesCommand
{
    /** @var list<array<string, mixed>> */
    private const array STEPS = [
        ['command' => 'doctrine:database:create', '--if-not-exists' => true],
        ['command' => 'doctrine:migrations:migrate', '--allow-no-migration' => true],
        ['command' => 'doctrine:fixtures:load', '--group' => ['dev']],
        // Outside the transaction of the fixtures: the rebuild takes a lock that cannot be acquired inside it.
        ['command' => 'app:statistics:rebuild-closure-volume-projection', '--apply' => true],
        ['command' => 'app:statistics:refresh-mviews', '--apply' => true],
    ];

    public function __construct(
        private DatabaseResetApproval $approval,
        #[Autowire(param: 'kernel.environment')]
        private string $kernelEnvironment,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        OutputInterface $output,
        Application $application,
        #[Argument(description: 'Stop when the application runs in another environment than this one: dev or demo')]
        ?string $environment = null,
        #[Option(description: 'Approve without a question that existing data is deleted; the checks still run')]
        bool $replaceData = false,
    ): int {
        if (null !== $environment && $environment !== $this->kernelEnvironment) {
            $io->error(sprintf('This needs APP_ENV=%s, but the application runs with APP_ENV=%s. Set APP_ENV in .env.local. For an empty installation use "composer setup-instance".', $environment, $this->kernelEnvironment));

            return Command::FAILURE;
        }

        if (!$this->approval->isGranted($io, $replaceData)) {
            return Command::FAILURE;
        }

        foreach (self::STEPS as $step) {
            $input = new ArrayInput($step);
            $input->setInteractive(false);
            $status = $application->doRun($input, $output);
            if (Command::SUCCESS !== $status) {
                $io->error(sprintf('"%s" failed. The sample data is not complete.', $step['command']));

                return $status;
            }
        }

        $io->success('The sample data and its statistics are ready.');

        return Command::SUCCESS;
    }
}
