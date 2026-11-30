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
     * Several overlapping partitions, e.g. the rows and the columns of a matrix with their totals (#1859). A partition
     * with exactly one hidden cell gets its secondary suppression like {@see self::partition()}; a cell hidden that way
     * can leave another partition with one hidden cell, so this repeats until nothing changes.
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
            $reason = $hospitalsOnly
                ? self::hospitalReason($cell['hospitalIds'], $ownHospitalIds)
                : self::reason($cell['cases'], $cell['hospitalIds'], $ownHospitalIds);
            if ($reason instanceof CellSuppressionReason) {
                $hidden[$key] = $reason;
            }
        }

        do {
            $changed = false;
            foreach ($partitions as $partition) {
                $hiddenInPartition = array_filter($partition, static fn (int|string $key): bool => isset($hidden[$key]));
                if (1 !== \count($hiddenInPartition)) {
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
     * Cells of one partition, i.e. cells that together add up to a total that is shown. When exactly one cell is
     * hidden, the smallest shown cell with foreign hospitals is hidden as well (secondary suppression), so the
     * hidden one cannot be recovered by subtracting the others from the total.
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
        $hidden = [];
        foreach ($cells as $key => $cell) {
            $reason = self::reason($cell['cases'], $cell['hospitalIds'], $ownHospitalIds);
            if ($reason instanceof CellSuppressionReason) {
                $hidden[$key] = $reason;
            }
        }

        if (1 !== \count($hidden)) {
            return $hidden;
        }

        $complementKey = null;
        $complementCases = null;
        foreach ($cells as $key => $cell) {
            if (isset($hidden[$key]) || $cell['cases'] <= 0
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
        }

        return $hidden;
    }
}
