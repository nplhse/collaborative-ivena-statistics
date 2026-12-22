<?php

declare(strict_types=1);

namespace App\Allocation\UI\Console\Command;

use App\Allocation\Application\Contracts\HospitalLookupInterface;
use App\Allocation\Application\HospitalDataRemoval\HospitalDataRemover;
use App\Allocation\Domain\Entity\Hospital;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Removes all data of a hospital (#1539, ADR 052 section 9) from the console, for operators: the preview lists what
 * would be removed; `--apply` asks for the hospital's name and then queues the removal. The hospital row stays.
 */
#[AsCommand(
    name: 'app:hospital:remove-data',
    description: 'Remove all data of a hospital; the hospital itself stays (preview unless --apply).',
)]
final readonly class RemoveHospitalDataCommand
{
    public function __construct(
        private HospitalLookupInterface $hospitalLookup,
        private HospitalDataRemover $remover,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        InputInterface $input,
        #[Argument(description: 'Hospital (ID) whose data is removed', name: 'hospital')]
        int $hospitalId,
        #[Option(description: 'Queue the removal; without it the command only previews', name: 'apply')]
        bool $apply = false,
    ): int {
        $hospital = $this->hospitalLookup->findById($hospitalId);
        if (!$hospital instanceof Hospital) {
            $io->error(\sprintf('Unknown hospital id %d.', $hospitalId));

            return Command::FAILURE;
        }

        $name = (string) $hospital->getName();
        $io->title(\sprintf('Remove the data of %s (#%d)', $name, $hospitalId));
        if ($hospital->isDataRemovalPending()) {
            $io->warning('A removal of this hospital\'s data is already running.');

            return Command::FAILURE;
        }

        $rows = [];
        foreach ($this->remover->preview($hospital) as $step => $items) {
            foreach ($items as $item => $count) {
                $rows[] = [$step, $item, $count];
            }
        }[] === $rows ? $io->text('The hospital has no data to remove.') : $io->table(['Step', 'Item', 'Rows'], $rows);
        $io->text('The hospital stays, no longer participates and loses its responsible person. This cannot be undone.');

        $blocking = $this->remover->blockingPlugins();
        if ([] !== $blocking) {
            $io->error(\sprintf('No removal can start while a plugin is removed with its data kept (%s). Reinstall the plugin or purge its data first.', implode(', ', $blocking)));

            return Command::FAILURE;
        }

        if (!$apply) {
            $io->note('Dry run: nothing was changed. Re-run with --apply to remove the data.');

            return Command::SUCCESS;
        }

        if ($input->isInteractive() && $io->ask('Type the hospital name to confirm') !== $name) {
            $io->error('The name does not match; nothing was changed.');

            return Command::FAILURE;
        }

        // A running removal was refused above; the remover checks it again.
        $run = $this->remover->request($hospital, null);

        $io->success(\sprintf('The removal was queued as run #%d; a worker removes the data, the audit log records the result (hospital.data_removed).', (int) $run->getId()));

        return Command::SUCCESS;
    }
}
