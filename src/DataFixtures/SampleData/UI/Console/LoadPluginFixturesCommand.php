<?php

declare(strict_types=1);

namespace App\DataFixtures\SampleData\UI\Console;

use App\DataFixtures\FixtureVolumeResolver;
use App\DataFixtures\SampleData\Application\Event\SampleDataGenerated;
use App\DataFixtures\SampleData\Infrastructure\Query\SampleDataHospitalsQuery;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\When;

#[AsCommand(
    name: 'app:fixtures:load-plugins',
    description: 'Let the plugins add their sample data to the existing sample data and update the statistics; deletes nothing.',
)]
#[When(env: 'dev')]
#[When(env: 'test')]
#[When(env: 'demo')]
final readonly class LoadPluginFixturesCommand
{
    private const array STATISTICS = ['app:statistics:rebuild-closure-volume-projection', 'app:statistics:refresh-mviews'];

    public function __construct(
        private SampleDataHospitalsQuery $sampleData,
        private FixtureVolumeResolver $volumeResolver,
        private EventDispatcherInterface $events,
    ) {
    }

    public function __invoke(SymfonyStyle $io, OutputInterface $output, Application $application): int
    {
        $existing = $this->sampleData->find();
        if ([] !== $existing->skipped) {
            $io->warning(sprintf('Left out, because real imports exist in the period: %s.', implode(', ', $existing->skipped)));
        }
        if (!$existing->firstDay instanceof \DateTimeImmutable || !$existing->lastDay instanceof \DateTimeImmutable) {
            $io->error('There is no hospital with sample data that a plugin could extend. Nothing was changed. Load the sample data first with "app:fixtures:load".');

            return Command::FAILURE;
        }

        $volume = $this->volumeResolver->resolve();
        $this->events->dispatch(new SampleDataGenerated($existing->hospitalIds, $existing->firstDay, $existing->lastDay, $volume->profile, $volume->seed, $output));

        foreach (self::STATISTICS as $command) {
            $input = new ArrayInput(['command' => $command, '--apply' => true]);
            $input->setInteractive(false);
            $status = $application->doRun($input, $output);
            if (Command::SUCCESS !== $status) {
                $io->error(sprintf('"%s" failed. The statistics are not up to date.', $command));

                return $status;
            }
        }

        $io->success('The plugins have run, and the statistics are up to date.');

        return Command::SUCCESS;
    }
}
