<?php

declare(strict_types=1);

namespace App\Allocation\Application\Explore\Catalog;

/**
 * The years of a catalog coverage and which of them hide their count (#1860, #2796).
 *
 * A year that fails CatalogPrivacyPolicy hides its count. The years add up to the shown total, so the hidden years
 * together are the total minus the shown years. They are checked as one cell, with their hospitals united; while they
 * fail the rule, the smallest shown year is hidden as well (as #2517 for top lists).
 */
final class CatalogYearBreakdown
{
    /**
     * @param list<array{year: int|string, hospital_id: int|string, count: int|string}> $rows allocations per year and hospital
     *
     * @return list<array{year: int, count: int, hidden: bool}>
     */
    public static function fromRows(array $rows): array
    {
        $countsByYear = self::countsByYear($rows);
        $hidden = array_filter($countsByYear, self::isSuppressed(...));

        while ([] !== $hidden) {
            $combined = [];
            foreach ($hidden as $counts) {
                foreach ($counts as $hospitalId => $count) {
                    $combined[$hospitalId] = ($combined[$hospitalId] ?? 0) + $count;
                }
            }
            if (!self::isSuppressed($combined)) {
                break;
            }

            $shown = array_diff_key($countsByYear, $hidden);
            if ([] === $shown) {
                break;
            }
            $sums = array_map(array_sum(...), $shown);
            $smallest = array_keys($sums, min($sums), true)[0];
            $hidden[$smallest] = $countsByYear[$smallest];
        }

        $years = [];
        foreach ($countsByYear as $year => $counts) {
            $years[] = ['year' => $year, 'count' => array_sum($counts), 'hidden' => isset($hidden[$year])];
        }

        return $years;
    }

    /**
     * The years with their counts and nothing hidden, for a page that describes one hospital on purpose.
     *
     * @param list<array{year: int|string, hospital_id: int|string, count: int|string}> $rows allocations per year and hospital
     *
     * @return list<array{year: int, count: int, hidden: bool}>
     */
    public static function withoutSuppression(array $rows): array
    {
        $years = [];
        foreach (self::countsByYear($rows) as $year => $counts) {
            $years[] = ['year' => $year, 'count' => array_sum($counts), 'hidden' => false];
        }

        return $years;
    }

    /**
     * @param array<int, int> $countsByHospital
     */
    private static function isSuppressed(array $countsByHospital): bool
    {
        return CatalogPrivacyPolicy::isSuppressed(
            array_sum($countsByHospital),
            \count($countsByHospital),
            [] === $countsByHospital ? 0 : max($countsByHospital),
        );
    }

    /**
     * @param list<array{year: int|string, hospital_id: int|string, count: int|string}> $rows
     *
     * @return array<int, array<int, int>> year => hospital id => allocations
     */
    private static function countsByYear(array $rows): array
    {
        $countsByYear = [];
        foreach ($rows as $row) {
            $countsByYear[(int) $row['year']][(int) $row['hospital_id']] = (int) $row['count'];
        }
        ksort($countsByYear);

        return $countsByYear;
    }
}
