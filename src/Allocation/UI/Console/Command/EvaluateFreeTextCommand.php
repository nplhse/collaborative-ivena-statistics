<?php

declare(strict_types=1);

namespace App\Allocation\UI\Console\Command;

use App\Allocation\Application\FreeText\FreeTextEvaluationScope;
use App\Allocation\Application\FreeText\FreeTextEvaluator;
use App\Allocation\Application\FreeText\FreeTextGrouping;
use App\Allocation\Application\FreeText\FreeTextPatternCatalog;
use App\Allocation\Application\FreeText\SmallCellPolicy;
use App\Shared\UI\Console\Input\DayRange;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Aggregate-only evaluation of the IVENA free text `allocation.notes` (#1571, decision D9): fill rate, lengths,
 * candidate facts, personal-data indicators and EMS radio call signs. Prints counts only, never text, and applies
 * the small-cell rule to every breakdown. Read only.
 */
#[AsCommand(
    name: 'app:allocation:evaluate-free-text',
    description: 'Count fill rate, lengths, keywords, personal-data indicators and radio call signs in the allocation free text. Counts only, read only. Exit code 2 for invalid options.',
)]
final readonly class EvaluateFreeTextCommand
{
    private const string TIMEZONE = 'Europe/Berlin';

    public function __construct(
        private FreeTextEvaluator $evaluator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $hospital
     */
    public function __invoke(
        SymfonyStyle $io,
        OutputInterface $output,
        #[Option(description: 'Limit to these hospital ids (repeatable)')]
        array $hospital = [],
        #[Option(description: 'First day of the IVENA time (YYYY-MM-DD, Europe/Berlin); without --to through yesterday. Without --from: all data')]
        ?string $from = null,
        #[Option(description: 'Last day of the IVENA time (YYYY-MM-DD, inclusive); needs --from')]
        ?string $to = null,
        #[Option(description: 'Break the counts down by total, hospital or month')]
        string $by = 'total',
        #[Option(description: 'Counts from 1 to N-1 in breakdowns are shown as "< N"; 1 shows every count')]
        int $minCell = SmallCellPolicy::DEFAULT_MIN_CELL,
        #[Option(description: 'Output format: table or json')]
        string $format = 'table',
    ): int {
        $grouping = FreeTextGrouping::tryFrom(strtolower($by));
        if (null === $grouping) {
            $io->error(\sprintf('Unknown --by "%s"; use total, hospital or month.', $by));

            return Command::INVALID;
        }
        if (!\in_array($format, ['table', 'json'], true)) {
            $io->error(\sprintf('Unknown --format "%s"; use table or json.', $format));

            return Command::INVALID;
        }
        if ($minCell < 1) {
            $io->error('--min-cell must be at least 1.');

            return Command::INVALID;
        }

        $hospitalIds = [];
        foreach ($hospital as $value) {
            if (1 !== preg_match('/^[1-9][0-9]*$/', $value)) {
                $io->error(\sprintf('Invalid --hospital "%s"; use the integer hospital id.', $value));

                return Command::INVALID;
            }
            $hospitalIds[] = (int) $value;
        }
        $hospitalIds = array_values(array_unique($hospitalIds));

        $range = null;
        if (null !== $from || null !== $to) {
            $yesterday = $this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE))->modify('yesterday');
            try {
                $range = DayRange::fromOptions($from, $to, null, 1, $yesterday);
            } catch (\InvalidArgumentException $exception) {
                $io->error($exception->getMessage());

                return Command::INVALID;
            }
        }

        $scope = new FreeTextEvaluationScope(
            $hospitalIds,
            $range?->first(),
            $range?->last()->modify('+1 day'),
            $grouping,
        );
        $report = $this->evaluator->evaluate($scope, new SmallCellPolicy($minCell), $range?->label() ?? 'all');

        if ('json' === $format) {
            $output->writeln(json_encode($report, \JSON_PRETTY_PRINT | \JSON_PRESERVE_ZERO_FRACTION | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));

            return Command::SUCCESS;
        }

        $this->renderTable($io, $report, new SmallCellPolicy($minCell));

        return Command::SUCCESS;
    }

    /**
     * @param array<string, mixed> $report as built by {@see FreeTextEvaluator::evaluate()}
     */
    private function renderTable(SymfonyStyle $io, array $report, SmallCellPolicy $policy): void
    {
        $show = static fn (?int $count): string => null === $count ? $policy->label() : (string) $count;
        $percent = static fn (?float $value): string => null === $value ? '–' : \sprintf('%.1f %%', $value);

        /** @var array{hospitals: list<int>|string, period: string, by: string, min_cell: int} $scope */
        $scope = $report['scope'];
        $io->title('Free-text evaluation (allocation.notes)');
        $io->definitionList(
            ['Hospitals' => \is_array($scope['hospitals']) ? implode(', ', $scope['hospitals']) : $scope['hospitals']],
            ['Period (IVENA time)' => $scope['period']],
            ['Breakdown' => $scope['by']],
            ['Small cells' => 1 === $scope['min_cell'] ? 'shown exactly (--min-cell=1)' : \sprintf('1 to %d shown as "%s"', $scope['min_cell'] - 1, $policy->label())],
        );

        /** @var array<string, array{rows: ?int, null: ?int, blank: ?int, filled: ?int, filled_share: ?float}> $fill */
        $fill = $report['fill'];
        if ([] === $fill) {
            $io->note('No allocation in this scope.');

            return;
        }

        $io->section('Fill rate');
        $rows = [];
        foreach ($fill as $group => $row) {
            $rows[] = [$group, $show($row['rows']), $show($row['null']), $show($row['blank']), $show($row['filled']), $percent($row['filled_share'])];
        }
        $io->table(['Group', 'Allocations', 'NULL', 'Blank', 'Filled', 'Filled %'], $rows);

        $io->section('Length of filled notes (characters)');
        /** @var array<string, array<string, ?int>> $lengths */
        $lengths = $report['lengths'];
        $rows = [];
        foreach ($lengths as $group => $buckets) {
            $rows[] = [$group, ...array_map($show, array_values($buckets))];
        }
        $io->table(['Group', ...array_column(FreeTextPatternCatalog::LENGTH_BUCKETS, 0)], $rows);

        $io->section('Patterns (filled notes with at least one match)');
        /** @var array<string, array<string, array{rows: ?int, share_of_filled: ?float}>> $patterns */
        $patterns = $report['patterns'];
        $rows = [];
        foreach ($patterns as $group => $counts) {
            foreach ($counts as $key => $count) {
                $rows[] = [$group, $key, $show($count['rows']), $percent($count['share_of_filled'])];
            }
        }
        $io->table(['Group', 'Pattern', 'Notes', '% of filled'], $rows);

        $io->section('Radio call signs');
        /** @var array<string, array{rows: ?int, rows_with_several: ?int, occurrences: ?int, date_like: ?int, separators: array<string, ?int>, prefixes: array<string, ?int>}> $callSigns */
        $callSigns = $report['call_signs'];
        if ([] === $callSigns) {
            $io->text('No call sign found.');
        } else {
            $rows = [];
            foreach ($callSigns as $group => $summary) {
                $rows[] = [
                    $group,
                    $show($summary['rows']),
                    $show($summary['rows_with_several']),
                    $show($summary['occurrences']),
                    $show($summary['date_like']),
                    ...array_map($show, array_values($summary['separators'])),
                ];
            }
            $io->table(['Group', 'Notes', 'Notes with 2+', 'Occurrences', 'Date-like', ...FreeTextPatternCatalog::CALL_SIGN_SEPARATORS], $rows);

            $rows = [];
            foreach ($callSigns as $group => $summary) {
                $rows[] = [$group, ...array_map($show, array_values($summary['prefixes']))];
            }
            $io->table(['Group', ...FreeTextPatternCatalog::CALL_SIGN_PREFIXES], $rows);
        }

        /** @var list<array{middle_group: int, total: ?int, prefixes: array<string, ?int>, transport_types: array<string, ?int>, physician: array<string, ?int>}> $middleGroups */
        $middleGroups = $report['middle_groups'];
        if ([] !== $middleGroups) {
            $io->section('Call signs per middle group and prefix (whole scope, date-like candidates excluded)');
            $rows = [];
            foreach ($middleGroups as $entry) {
                $rows[] = [(string) $entry['middle_group'], $show($entry['total']), ...array_map($show, array_values($entry['prefixes']))];
            }
            $io->table(['Middle group', 'Total', ...FreeTextPatternCatalog::CALL_SIGN_PREFIXES], $rows);

            $io->section('Call signs per middle group and structured fields');
            $rows = [];
            foreach ($middleGroups as $entry) {
                $rows[] = [
                    (string) $entry['middle_group'],
                    ...array_map($show, array_values($entry['transport_types'])),
                    ...array_map($show, array_values($entry['physician'])),
                ];
            }
            $io->table(['Middle group', 'Ground', 'Air', 'Transport unknown', 'Physician yes', 'Physician no', 'Physician unknown'], $rows);
        }

        $io->section('Pattern definitions');
        /** @var list<array{key: string, category: string, description: string}> $definitions */
        $definitions = $report['pattern_definitions'];
        $io->table(['Pattern', 'Category', 'Looks for'], array_map(static fn (array $d): array => [$d['key'], $d['category'], $d['description']], $definitions));

        if ($report['suppressed_cells'] > 0) {
            $io->note(\sprintf(
                '%d cell(s) below %d are shown as "%s". Totals over all hospitals without breakdown are exact. Share breakdowns only together with their total.',
                $report['suppressed_cells'],
                $scope['min_cell'],
                $policy->label(),
            ));
        }
        $io->success('Counts only; no free text was printed.');
    }
}
