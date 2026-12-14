<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText;

use App\Allocation\Application\Contracts\FreeTextCallSignReaderInterface;
use App\Allocation\Application\Contracts\FreeTextFillReaderInterface;
use App\Allocation\Application\Contracts\FreeTextPatternReaderInterface;

/**
 * Aggregate-only evaluation of the IVENA free text `allocation.notes` (#1571, decision D9). Collects the counts of
 * the readers and applies the small-cell rule: cells that cover every hospital without breakdown stay exact, every
 * other cell from 1 to `minCell - 1` becomes `null`, and the middle-group cross tables are suppressed in every scope.
 * The result holds counts, shares, keys and ids only, never text of a note.
 */
final readonly class FreeTextEvaluator
{
    public function __construct(
        private FreeTextFillReaderInterface $fills,
        private FreeTextPatternReaderInterface $patterns,
        private FreeTextCallSignReaderInterface $callSigns,
    ) {
    }

    /**
     * Counts of the scope with every small cell already replaced by `null`.
     *
     * @return array{
     *     scope: array{hospitals: list<int>|string, period: string, by: string, min_cell: int},
     *     fill: array<string, array{rows: ?int, null: ?int, blank: ?int, filled: ?int, filled_share: ?float}>,
     *     lengths: array<string, array<string, ?int>>,
     *     patterns: array<string, array<string, array{rows: ?int, share_of_filled: ?float}>>,
     *     call_signs: array<string, array{rows: ?int, rows_with_several: ?int, occurrences: ?int, date_like: ?int, separators: array<string, ?int>, prefixes: array<string, ?int>}>,
     *     middle_groups: list<array{middle_group: int, total: ?int, prefixes: array<string, ?int>, transport_types: array<string, ?int>, physician: array<string, ?int>}>,
     *     pattern_definitions: list<array{key: string, category: string, description: string}>,
     *     suppressed_cells: int
     * }
     */
    public function evaluate(FreeTextEvaluationScope $scope, SmallCellPolicy $policy, string $periodLabel = 'all'): array
    {
        $exact = $scope->isOverallTotal();
        $suppressed = 0;
        $cell = static function (int $count, bool $exactCell) use ($policy, &$suppressed): ?int {
            if ($exactCell || !$policy->isSuppressed($count)) {
                return $count;
            }
            ++$suppressed;

            return null;
        };
        $share = static fn (?int $count, ?int $total): ?float => null === $count || null === $total || 0 === $total
            ? null
            : round(100 * $count / $total, 1);

        $fill = [];
        $lengths = [];
        $filledByGroup = [];
        foreach ($this->fills->fetch($scope) as $group => $row) {
            $filled = $cell($row['filled'], $exact);
            $rows = $cell($row['rows'], $exact);
            $filledByGroup[$group] = $filled;
            $fill[$group] = [
                'rows' => $rows,
                'null' => $cell($row['null'], $exact),
                'blank' => $cell($row['blank'], $exact),
                'filled' => $filled,
                'filled_share' => $share($filled, $rows),
            ];
            $lengths[$group] = array_map(static fn (int $count): ?int => $cell($count, $exact), $row['lengths']);
        }

        $patterns = [];
        foreach ($this->patterns->fetch($scope, FreeTextPatternCatalog::patterns()) as $group => $counts) {
            foreach ($counts as $key => $count) {
                $value = $cell($count, $exact);
                $patterns[$group][$key] = ['rows' => $value, 'share_of_filled' => $share($value, $filledByGroup[$group] ?? null)];
            }
        }

        $callSigns = [];
        foreach ($this->callSigns->summary($scope) as $group => $summary) {
            $callSigns[$group] = [
                'rows' => $cell($summary['rows'], $exact),
                'rows_with_several' => $cell($summary['rows_with_several'], $exact),
                'occurrences' => $cell($summary['occurrences'], $exact),
                'date_like' => $cell($summary['date_like'], $exact),
                'separators' => array_map(static fn (int $count): ?int => $cell($count, $exact), $summary['separators']),
                'prefixes' => array_map(static fn (int $count): ?int => $cell($count, $exact), $summary['prefixes']),
            ];
        }

        // Cross tables are fine-grained, so the rule applies to them in every scope.
        $middleGroups = [];
        foreach ($this->callSigns->middleGroups($scope) as $middle => $entry) {
            $middleGroups[] = [
                'middle_group' => $middle,
                'total' => $cell($entry['total'], false),
                'prefixes' => array_map(static fn (int $count): ?int => $cell($count, false), $entry['prefixes']),
                'transport_types' => array_map(static fn (int $count): ?int => $cell($count, false), $entry['transport_types']),
                'physician' => array_map(static fn (int $count): ?int => $cell($count, false), $entry['physician']),
            ];
        }

        $definitions = [];
        foreach (FreeTextPatternCatalog::patterns() as $pattern) {
            $definitions[] = ['key' => $pattern->key, 'category' => $pattern->category->value, 'description' => $pattern->description];
        }

        return [
            'scope' => [
                'hospitals' => [] === $scope->hospitalIds ? 'all' : $scope->hospitalIds,
                'period' => $periodLabel,
                'by' => $scope->grouping->value,
                'min_cell' => $policy->minCell,
            ],
            'fill' => $fill,
            'lengths' => $lengths,
            'patterns' => $patterns,
            'call_signs' => $callSigns,
            'middle_groups' => $middleGroups,
            'pattern_definitions' => $definitions,
            'suppressed_cells' => $suppressed,
        ];
    }
}
