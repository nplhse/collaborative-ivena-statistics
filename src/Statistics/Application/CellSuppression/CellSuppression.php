<?php

declare(strict_types=1);

namespace App\Statistics\Application\CellSuppression;

use App\Statistics\Application\ScopePrivacyPolicy;

/**
 * Decides which cells of a cross-hospital result are shown without their number (#1858).
 *
 * A cell is one count of a table, list or distribution, with the hospitals that contributed to it. Cells that only
 * contain the viewer's own hospitals are always shown. Otherwise a cell needs at least three contributing hospitals,
 * at least two of them foreign ("< 3 hospitals"), and at least ten cases ("< 10"). The hospital reason wins.
 * Derived values of a hidden cell (share, delta) are hidden by the caller as well.
 */
final class CellSuppression
{
    /**
     * @param list<int> $hospitalIds    hospitals that contributed to the cell
     * @param list<int> $ownHospitalIds hospitals of the viewer
     */
    public static function reason(int $cases, array $hospitalIds, array $ownHospitalIds): ?CellSuppressionReason
    {
        if ($cases <= 0) {
            return null;
        }

        // A cell with cases but without known hospitals is treated as too small: fail closed.
        if ([] === $hospitalIds) {
            return CellSuppressionReason::Hospitals;
        }

        $contributing = array_values(array_unique($hospitalIds));
        $foreign = array_diff($contributing, $ownHospitalIds);
        if ([] === $foreign) {
            return null;
        }

        if (\count($contributing) < ScopePrivacyPolicy::MIN_HOSPITALS_PER_CELL
            || \count($foreign) < ScopePrivacyPolicy::MIN_FOREIGN_HOSPITALS) {
            return CellSuppressionReason::Hospitals;
        }

        return $cases < ScopePrivacyPolicy::MIN_CASES_PER_CELL ? CellSuppressionReason::Cases : null;
    }

    /**
     * Only the hospital part of {@see self::reason()}: for cells that count hospitals, not cases (the hospital data
     * source and profiles of one value per hospital, #1859). A cell of the viewer's own hospitals only is shown.
     *
     * @param list<int> $hospitalIds
     * @param list<int> $ownHospitalIds
     */
    public static function hospitalReason(array $hospitalIds, array $ownHospitalIds): ?CellSuppressionReason
    {
        return [] === $hospitalIds ? null : self::reason(ScopePrivacyPolicy::MIN_CASES_PER_CELL, $hospitalIds, $ownHospitalIds);
    }

    /**
     * Several overlapping partitions, e.g. the rows and the columns of a matrix with their totals (#1859). Each
     * partition gets its secondary suppression like {@see self::partition()}; a cell hidden that way can change
     * another partition, so this repeats until nothing changes.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, array{cases: int, hospitalIds: list<int>}> $cells
     * @param list<list<TKey>>                                       $partitions
     * @param list<int>                                              $ownHospitalIds
     * @param bool                                                   $hospitalsOnly  cells count hospitals: only the hospital rule applies
     *
     * @return array<TKey, CellSuppressionReason> hidden cells only
     */
    public static function partitions(array $cells, array $partitions, array $ownHospitalIds, bool $hospitalsOnly = false): array
    {
        $hidden = [];
        foreach ($cells as $key => $cell) {
            $reason = self::cellReason($cell, $ownHospitalIds, $hospitalsOnly);
            if ($reason instanceof CellSuppressionReason) {
                $hidden[$key] = $reason;
            }
        }

        do {
            $changed = false;
            foreach ($partitions as $partition) {
                $hiddenInPartition = array_values(array_filter($partition, static fn (int|string $key): bool => isset($hidden[$key])));
                if (!self::needsComplement($cells, $hiddenInPartition, $ownHospitalIds, $hospitalsOnly)) {
                    continue;
                }

                $complementKey = null;
                $complementCases = null;
                foreach ($partition as $key) {
                    $cell = $cells[$key] ?? null;
                    if (null === $cell || isset($hidden[$key]) || $cell['cases'] <= 0
                        || [] === array_diff($cell['hospitalIds'], $ownHospitalIds)) {
                        continue;
                    }

                    if (null === $complementCases || $cell['cases'] < $complementCases) {
                        $complementKey = $key;
                        $complementCases = $cell['cases'];
                    }
                }

                if (null !== $complementKey) {
                    $hidden[$complementKey] = CellSuppressionReason::Complementary;
                    $changed = true;
                }
            }
        } while ($changed);

        return $hidden;
    }

    /**
     * Cells of one partition, i.e. cells that together add up to a total that is shown. The hidden cells together
     * are the total minus the shown cells, so they must pass the rule together: cases added up, hospitals united
     * (#2517). While they do not, the smallest shown cell with foreign hospitals is hidden as well (secondary
     * suppression). A single hidden cell always gets such a complement, because the subtraction would give it away.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, array{cases: int, hospitalIds: list<int>}> $cells
     * @param list<int>                                              $ownHospitalIds
     *
     * @return array<TKey, CellSuppressionReason> hidden cells only
     */
    public static function partition(array $cells, array $ownHospitalIds): array
    {
        return self::partitions($cells, [array_keys($cells)], $ownHospitalIds);
    }

    /**
     * A partition needs a further complement when exactly one of its cells is hidden (it equals the total minus the
     * shown cells, even when it was hidden as a complement itself), or when its hidden cells together fail the rule.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, array{cases: int, hospitalIds: list<int>}> $cells
     * @param list<TKey>                                             $hiddenKeys
     * @param list<int>                                              $ownHospitalIds
     */
    public static function needsComplement(array $cells, array $hiddenKeys, array $ownHospitalIds, bool $hospitalsOnly = false): bool
    {
        if ([] === $hiddenKeys) {
            return false;
        }

        if (1 === \count($hiddenKeys)) {
            return true;
        }

        $cases = 0;
        $hospitalIds = [];
        foreach ($hiddenKeys as $key) {
            $cases += $cells[$key]['cases'] ?? 0;
            $hospitalIds = [...$hospitalIds, ...($cells[$key]['hospitalIds'] ?? [])];
        }

        return self::cellReason(['cases' => $cases, 'hospitalIds' => array_values(array_unique($hospitalIds))], $ownHospitalIds, $hospitalsOnly) instanceof CellSuppressionReason;
    }

    /**
     * @param array{cases: int, hospitalIds: list<int>} $cell
     * @param list<int>                                 $ownHospitalIds
     */
    private static function cellReason(array $cell, array $ownHospitalIds, bool $hospitalsOnly): ?CellSuppressionReason
    {
        // Without known hospitals, reason() decides whether the cell is empty or too small.
        return $hospitalsOnly && [] !== $cell['hospitalIds']
            ? self::hospitalReason($cell['hospitalIds'], $ownHospitalIds)
            : self::reason($cell['cases'], $cell['hospitalIds'], $ownHospitalIds);
    }
}
