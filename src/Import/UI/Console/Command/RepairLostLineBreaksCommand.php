<?php

declare(strict_types=1);

namespace App\Import\UI\Console\Command;

use App\Import\Application\Repair\LostLineBreakFieldReport;
use App\Import\Application\Repair\LostLineBreakImportReport;
use App\Import\Application\Repair\LostLineBreakRepairService;
use App\Import\Domain\Enum\ImportType;
use App\Import\UI\Console\Input\RepairLostLineBreaksInput;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\MapInput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:import:repair-lost-line-breaks',
    description: 'Restore line breaks in stored remarks and notes that the CSV reader dropped before #1003. Not for routine use.',
)]
final readonly class RepairLostLineBreaksCommand
{
    public function __construct(
        private LostLineBreakRepairService $repairService,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[MapInput] RepairLostLineBreaksInput $input,
    ): int {
        $io->title('Repair lost line breaks (#1006)');
        if ($input->dryRun) {
            $io->note('Dry run: nothing is written.');
        }

        $type = null === $input->type ? null : ImportType::from($input->type);
        $reports = $this->repairService->run($type, $input->onlyImportId, $input->dryRun);

        $rows = [];
        $missing = [];
        foreach ($reports as $report) {
            if (!$report->sourceStatus->isReady()) {
                $missing[] = $report;
                continue;
            }
            foreach ($report->fields as $field) {
                if (0 === $field->valuesWithBreaks) {
                    continue;
                }
                $rows[] = $this->row($report, $field);
            }
        }

        $io->section('Imports with multi-line source values');
        if ([] === $rows) {
            $io->writeln('None.');
        } else {
            $io->table(
                ['Import', 'Type', 'Hospital', 'Field', 'Source values', 'Intact rows', 'Affected rows', 'Repaired rows', 'Ambiguous', 'Too long'],
                $rows,
            );
        }

        if ([] !== $missing) {
            $io->section('Skipped (source file not available)');
            $io->table(
                ['Import', 'Type', 'Hospital', 'Source'],
                array_map(static fn (LostLineBreakImportReport $report): array => [
                    (string) $report->importId,
                    $report->type,
                    $report->hospital ?? '-',
                    $report->sourceStatus->value,
                ], $missing),
            );
        }

        $affected = array_sum(array_map(static fn (LostLineBreakImportReport $report): int => $report->affectedRows(), $reports));
        $repaired = array_sum(array_map(static fn (LostLineBreakImportReport $report): int => $report->repairedRows(), $reports));
        $io->success($input->dryRun
            ? \sprintf('Dry run finished: %d stored row(s) can be restored. Re-run without --dry-run to write them.', $affected)
            : \sprintf('Repair finished: %d stored row(s) restored.', $repaired));

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function row(LostLineBreakImportReport $report, LostLineBreakFieldReport $field): array
    {
        return [
            (string) $report->importId,
            $report->type,
            $report->hospital ?? '-',
            $field->field->value,
            (string) $field->valuesWithBreaks,
            (string) $field->intactRows,
            (string) $field->affectedRows,
            (string) $field->repairedRows,
            (string) $field->ambiguousValues,
            (string) $field->tooLongValues,
        ];
    }
}
