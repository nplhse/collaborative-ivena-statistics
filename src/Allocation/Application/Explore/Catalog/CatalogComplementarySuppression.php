<?php

declare(strict_types=1);

namespace App\Allocation\Application\Explore\Catalog;

/**
 * The entries of a catalog dimension that hide their count (#1860, #2922).
 *
 * An entry that fails CatalogPrivacyPolicy hides its count. A shown total that contains entries completely (the
 * allocations of an indication group, of a state, of all allocations) would give the hidden ones away: the total minus
 * its shown entries is what is left of it. That rest is checked as one cell, with its hospitals united; while it fails
 * the rule, the smallest shown entry of the total is hidden as well (as #2796 for years and #2517 for top lists). This
 * repeats over all totals until nothing changes, because an entry hidden for one total can open another one.
 */
final class CatalogComplementarySuppression
{
    /**
     * @param array<int, array<int, int>>                              $entries entry id => hospital id => allocations
     * @param list<array{counts: array<int, int>, entries: list<int>}> $totals  each with its allocations per hospital and the entries whose allocations all lie within it
     *
     * @return array<int, true> the hidden entry ids
     */
    public static function hiddenEntries(array $entries, array $totals): array
    {
        $hidden = [];
        foreach ($entries as $id => $counts) {
            if (self::isSuppressed($counts)) {
                $hidden[$id] = true;
            }
        }

        // A total that fails the rule itself is not shown, so nothing can be worked out from it.
        $totals = array_values(array_filter($totals, static fn (array $total): bool => !self::isSuppressed($total['counts'])));

        do {
            $changed = false;
            foreach ($totals as $total) {
                $shown = array_values(array_filter(
                    $total['entries'],
                    static fn (int $id): bool => isset($entries[$id]) && !isset($hidden[$id]),
                ));
                $rest = self::rest($total['counts'], array_map(static fn (int $id): array => $entries[$id], $shown));
                if ([] === $rest || [] === $shown || !self::isSuppressed($rest)) {
                    continue;
                }

                $hidden[self::smallest($entries, $shown)] = true;
                $changed = true;
            }
        } while ($changed);

        ksort($hidden);

        return $hidden;
    }

    /**
     * @param array<int, int>       $total
     * @param list<array<int, int>> $shown
     *
     * @return array<int, int> hospital id => allocations of the total that no shown entry holds
     */
    private static function rest(array $total, array $shown): array
    {
        foreach ($shown as $counts) {
            foreach ($counts as $hospitalId => $count) {
                $total[$hospitalId] = ($total[$hospitalId] ?? 0) - $count;
            }
        }

        return array_filter($total, static fn (int $count): bool => $count > 0);
    }

    /**
     * @param array<int, array<int, int>> $entries
     * @param non-empty-list<int>         $ids
     */
    private static function smallest(array $entries, array $ids): int
    {
        sort($ids);
        $smallest = $ids[0];
        foreach ($ids as $id) {
            if (array_sum($entries[$id]) < array_sum($entries[$smallest])) {
                $smallest = $id;
            }
        }

        return $smallest;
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
}
