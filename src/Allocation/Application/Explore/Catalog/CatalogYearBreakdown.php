<?php

declare(strict_types=1);

namespace App\Allocation\Application\Explore\Catalog;

/**
 * The years of a catalog coverage and which of them hide their count (#1860, #2796).
 *
 * A year that fails CatalogPrivacyPolicy hides its count. The years add up to the shown total, so the hidden years
 * together are the total minus the shown years. They are checked as one cell, with their hospitals united; while they
 * fail the rule, the smallest shown year is hidden as well (as #2517 for top lists).
 *
 * A page whose members have pages of their own (an indication group, a state, a speciality) also hides a year when
 * that year minus the years its members show fails the rule (#2922): the difference would give the hidden years of
 * the members away.
 */
final class CatalogYearBreakdown
{
    /**
     * @param list<array{year: int|string, hospital_id: int|string, count: int|string}> $rows        allocations per year and hospital
     * @param list<int>                                                                 $hiddenYears years that hide their count in any case ({@see self::givenAwayByMembers()})
     *
     * @return list<array{year: int, count: int, hidden: bool}>
     */
    public static function fromRows(array $rows, array $hiddenYears = []): array
    {
        $countsByYear = self::countsByYear($rows);
        $hidden = self::hiddenYears($countsByYear, $hiddenYears);

        $years = [];
        foreach ($countsByYear as $year => $counts) {
            $years[] = ['year' => $year, 'count' => array_sum($counts), 'hidden' => isset($hidden[$year])];
        }

        return $years;
    }

    /**
     * The years of a page that hide their count because the years its members show would give a hidden year away.
     *
     * @param array<int, array<int, int>>             $years         year => hospital id => allocations of the page
     * @param array<int, array<int, array<int, int>>> $memberYears   member id => year => hospital id => allocations, for
     *                                                               the members whose allocations all lie within the page
     * @param array<int, true>                        $hiddenMembers member id => true for every member that hides its count
     *
     * @return list<int>
     */
    public static function givenAwayByMembers(array $years, array $memberYears, array $hiddenMembers): array
    {
        $rest = $years;
        foreach (array_diff_key($memberYears, $hiddenMembers) as $countsByYear) {
            ksort($countsByYear);
            foreach (array_diff_key($countsByYear, self::hiddenYears($countsByYear)) as $year => $counts) {
                foreach ($counts as $hospitalId => $count) {
                    $rest[$year][$hospitalId] = ($rest[$year][$hospitalId] ?? 0) - $count;
                }
            }
        }

        $givenAway = [];
        foreach ($rest as $year => $counts) {
            $counts = array_filter($counts, static fn (int $count): bool => $count > 0);
            if ([] !== $counts && self::isSuppressed($counts)) {
                $givenAway[] = $year;
            }
        }
        sort($givenAway);

        return $givenAway;
    }

    /**
     * @param array<int, array<int, int>> $countsByYear year => hospital id => allocations, sorted by year
     * @param list<int>                   $alsoHidden
     *
     * @return array<int, array<int, int>> the hidden years with their counts
     */
    private static function hiddenYears(array $countsByYear, array $alsoHidden = []): array
    {
        $hidden = array_filter($countsByYear, self::isSuppressed(...))
            + array_intersect_key($countsByYear, array_flip($alsoHidden));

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

        return $hidden;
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
