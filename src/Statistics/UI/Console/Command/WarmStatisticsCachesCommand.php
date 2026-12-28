<?php

declare(strict_types=1);

namespace App\Statistics\UI\Console\Command;

use App\Statistics\Application\Message\RefreshStatisticsCaches;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(
    name: 'app:statistics:warm-caches',
    description: 'Queue the warming of the default statistics views for the worker (preview unless --apply).',
)]
final readonly class WarmStatisticsCachesCommand
{
    public function __construct(private MessageBusInterface $messageBus)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Queue the warming; without it the command only says what it would do')]
        bool $apply = false,
    ): int {
        if (!$apply) {
            $io->note('Dry run: would queue the warming of the default views of Benchmarking, Case Flow, the overview, closed department assignments, the transport time profile and Closure Analytics. Nothing was queued. Re-run with --apply to queue it.');

            return Command::SUCCESS;
        }

        $this->messageBus->dispatch(new RefreshStatisticsCaches());
        $io->success('Warming queued. The worker computes the views in the background.');

        return Command::SUCCESS;
    }
}
