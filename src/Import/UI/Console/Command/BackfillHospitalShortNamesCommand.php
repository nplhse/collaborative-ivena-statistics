<?php

declare(strict_types=1);

namespace App\Import\UI\Console\Command;

use App\Allocation\Application\Hospital\ShortName\HospitalShortNameBackfill;
use App\Allocation\Application\Hospital\ShortName\ShortNameBackfillEntry;
use App\Allocation\Application\Hospital\ShortName\ShortNameMatchOutcome;
use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Import\Application\ShortName\ImportShortNameCollector;
use App\Import\Application\ShortName\StoredFileShortNames;
use App\Import\Domain\Enum\ImportType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Collects the IVENA hospital short names from the stored allocation and closure files and stores them (#2646,
 * ADR 055). A dry run by default; --apply writes. Names stored before keep their assignment.
 */
#[AsCommand(
    name: 'app:import:backfill-short-names',
    description: 'Collect the IVENA hospital short names from the stored import files and assign the clear ones.',
)]
final readonly class BackfillHospitalShortNamesCommand
{
    public function __construct(
        private ImportShortNameCollector $collector,
        private HospitalShortNameBackfill $backfill,
        private HospitalRepository $hospitalRepository,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Store the names; without it the command only reports what it would do')]
        bool $apply = false,
    ): int {
        $collection = $this->collector->collect();
        $entries = $this->backfill->run($collection->observations, $apply);
        $hospitalNames = $this->hospitalRepository->findIdNameMap();

        $io->table(
            ['Short name', 'Hospital', 'Decision', 'Score', 'Found in (rows)'],
            array_map(fn (ShortNameBackfillEntry $entry): array => [
                $entry->name,
                null === $entry->hospitalId ? '–' : $this->hospitalLabel($hospitalNames, $entry->hospitalId),
                $this->decision($entry),
                \sprintf('%.2f / %.2f', $entry->match->bestScore, $entry->match->secondScore),
                implode(', ', array_map(
                    fn (int $hospitalId, int $rows): string => \sprintf('%s (%d)', $this->hospitalLabel($hospitalNames, $hospitalId), $rows),
                    array_keys($entry->rowsByHospital),
                    $entry->rowsByHospital,
                )),
            ], $entries),
        );

        $conflicts = array_values(array_filter($entries, static fn (ShortNameBackfillEntry $entry): bool => $entry->isCatalogConflict()));
        foreach ($conflicts as $conflict) {
            $io->warning(\sprintf(
                'The short name "%s" is the catalog name of %s, but it was found only in files of other hospitals. Check the catalog entry.',
                $conflict->name,
                $this->hospitalLabel($hospitalNames, (int) $conflict->match->bestHospitalId),
            ));
        }

        $this->reportSkippedRows($io, $entries, $hospitalNames);
        $this->reportRowsOfOtherHospitals($io, $collection->files, $entries, $hospitalNames);

        $new = array_filter($entries, static fn (ShortNameBackfillEntry $entry): bool => !$entry->existing);
        $io->writeln(\sprintf(
            'Files read: %d, missing: %d. Names: %d (new: %d, of them assigned: %d, unassigned: %d). Conflicts with catalog names: %d.',
            $collection->filesRead,
            $collection->filesMissing,
            \count($entries),
            \count($new),
            \count(array_filter($new, static fn (ShortNameBackfillEntry $entry): bool => null !== $entry->hospitalId)),
            \count(array_filter($new, static fn (ShortNameBackfillEntry $entry): bool => null === $entry->hospitalId)),
            \count($conflicts),
        ));

        if (!$apply) {
            $io->note('Dry run: nothing was stored. Run again with --apply to store the names.');
        }

        return Command::SUCCESS;
    }

    /**
     * Imports skip rows with an unassigned name (#3404), so the report shows per hospital what is still open.
     *
     * @param list<ShortNameBackfillEntry> $entries
     * @param array<int, string>           $hospitalNames
     */
    private function reportSkippedRows(SymfonyStyle $io, array $entries, array $hospitalNames): void
    {
        $open = [];
        foreach ($entries as $entry) {
            if (null !== $entry->hospitalId) {
                continue;
            }
            foreach ($entry->rowsByHospital as $hospitalId => $rows) {
                $open[$hospitalId]['names'][] = \sprintf('%s (%d)', $entry->name, $rows);
                $open[$hospitalId]['rows'] = ($open[$hospitalId]['rows'] ?? 0) + $rows;
            }
        }

        if ([] === $open) {
            $io->success('Every short name in the stored files belongs to a hospital.');

            return;
        }

        $io->section('Unassigned names per hospital');
        $io->writeln('Imports skip rows with these names until the names are assigned.');
        $io->table(
            ['Imported for', 'Unassigned names (rows)', 'Rows'],
            array_map(
                fn (int $hospitalId, array $found): array => [$this->hospitalLabel($hospitalNames, $hospitalId), implode(', ', $found['names']), $found['rows']],
                array_keys($open),
                $open,
            ),
        );
    }

    /**
     * Imports from before the short name check can hold rows of other hospitals; a new run removes them (#3448).
     *
     * @param list<StoredFileShortNames>   $files
     * @param list<ShortNameBackfillEntry> $entries
     * @param array<int, string>           $hospitalNames
     */
    private function reportRowsOfOtherHospitals(SymfonyStyle $io, array $files, array $entries, array $hospitalNames): void
    {
        $hospitalByName = [];
        foreach ($entries as $entry) {
            if (null !== $entry->hospitalId) {
                $hospitalByName[HospitalShortName::normalize($entry->name)] = $entry->hospitalId;
            }
        }

        $table = [];
        $allocationImportIds = [];
        foreach ($files as $file) {
            $rows = $file->rowsStoredForOtherHospitals($hospitalByName);
            if ([] === $rows) {
                continue;
            }
            if (ImportType::ALLOCATION === $file->type) {
                $allocationImportIds[] = $file->importId;
            }
            $table[] = [
                $file->importId,
                $file->type->value,
                $this->hospitalLabel($hospitalNames, $file->hospitalId),
                implode(', ', array_map(
                    fn (int $hospitalId, int $count): string => \sprintf('%s (%d)', $this->hospitalLabel($hospitalNames, $hospitalId), $count),
                    array_keys($rows),
                    $rows,
                )),
            ];
        }

        if ([] === $table) {
            return;
        }

        $io->section('Imports with rows of other hospitals');
        $io->writeln('These imports did not run since the names are assigned. Process them again to remove the rows.');
        $io->table(['Import', 'Type', 'Imported for', 'Rows of'], $table);
        if ([] !== $allocationImportIds) {
            $io->writeln('Allocation imports: app:import:requeue-all --import='.implode(',', $allocationImportIds));
        }
    }

    private function decision(ShortNameBackfillEntry $entry): string
    {
        if ($entry->assignedAsOnlyName) {
            return 'assigned: only name in the files of the hospital';
        }
        if ($entry->existing) {
            return 'kept';
        }

        return match ($entry->match->outcome) {
            ShortNameMatchOutcome::Assigned => 'assigned',
            ShortNameMatchOutcome::NotSimilar => 'unassigned: no similar catalog name',
            ShortNameMatchOutcome::Ambiguous => 'unassigned: ambiguous',
            ShortNameMatchOutcome::NotInOwnFiles => 'unassigned: only in files of other hospitals',
        };
    }

    /**
     * @param array<int, string> $hospitalNames
     */
    private function hospitalLabel(array $hospitalNames, int $hospitalId): string
    {
        return \sprintf('%s [%d]', $hospitalNames[$hospitalId] ?? '?', $hospitalId);
    }
}
