<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Explore\Catalog;

use App\Allocation\Application\Explore\Catalog\CatalogComplementarySuppression;
use PHPUnit\Framework\TestCase;

/**
 * Hospitals 1, 2 and 3; an entry passes CatalogPrivacyPolicy with at least 10 allocations from 3 hospitals and no
 * hospital above 85 %. Entries are written as hospital id => allocations.
 */
final class CatalogComplementarySuppressionTest extends TestCase
{
    public function testEntriesThatPassAreShown(): void
    {
        $entries = [1 => [1 => 6, 2 => 6, 3 => 6], 2 => [1 => 5, 2 => 5, 3 => 5]];

        self::assertSame([], CatalogComplementarySuppression::hiddenEntries($entries, [self::total($entries)]));
    }

    public function testAnEntryThatFailsAloneHidesTheSmallestShownEntryOfItsTotal(): void
    {
        // #2922: the group holds A 18, B 15 and C 7. C fails (below 10), and 40 - 18 - 15 would give it away, so B,
        // the smallest shown member, is hidden as well. B and C together (22 at 3 hospitals, hospital 1 with 12 =
        // 55 %) pass, so A stays.
        $entries = [
            1 => [1 => 6, 2 => 6, 3 => 6],
            2 => [1 => 5, 2 => 5, 3 => 5],
            3 => [1 => 7],
        ];

        self::assertSame([2 => true, 3 => true], CatalogComplementarySuppression::hiddenEntries($entries, [self::total($entries)]));
    }

    public function testHiddenEntriesThatPassTogetherHideNothingElse(): void
    {
        // B (6 at hospital 1) and C (6 at hospitals 2 and 3) each fail, together they hold 12 at 3 hospitals (50 %).
        $entries = [
            1 => [1 => 6, 2 => 6, 3 => 6],
            2 => [1 => 6],
            3 => [2 => 3, 3 => 3],
        ];

        self::assertSame([2 => true, 3 => true], CatalogComplementarySuppression::hiddenEntries($entries, [self::total($entries)]));
    }

    public function testWithoutATotalOnlyTheEntriesThatFailAreHidden(): void
    {
        $entries = [1 => [1 => 6, 2 => 6, 3 => 6], 2 => [1 => 7]];

        self::assertSame([2 => true], CatalogComplementarySuppression::hiddenEntries($entries, []));
    }

    public function testATotalThatFailsItselfIsNotShownAndHidesNothingElse(): void
    {
        // A (10 at 3 hospitals, 40 %) passes, B (60 at hospital 1) fails. The total of 70 has hospital 1 at 64 = 91 %
        // and is not shown, so it cannot give B away, and A stays.
        $entries = [1 => [1 => 4, 2 => 3, 3 => 3], 2 => [1 => 60]];

        self::assertSame([2 => true], CatalogComplementarySuppression::hiddenEntries($entries, [self::total($entries)]));
    }

    public function testTheRestIsHiddenUntilItPassesTheShareRule(): void
    {
        // C (9 at hospital 1) fails. Hiding B (20, hospital 1 with 17 = 85 %, passes alone) leaves B and C with 29,
        // hospital 1 with 26 = 90 % > 85 %, which still fails. A (30) is hidden as well: A, B and C hold 59 with
        // hospital 1 at 36 = 61 %. D (60) stays.
        $entries = [
            1 => [1 => 10, 2 => 10, 3 => 10],
            2 => [1 => 17, 2 => 2, 3 => 1],
            3 => [1 => 9],
            4 => [1 => 20, 2 => 20, 3 => 20],
        ];

        self::assertSame(
            [1 => true, 2 => true, 3 => true],
            CatalogComplementarySuppression::hiddenEntries($entries, [self::total($entries)]),
        );
    }

    public function testAllocationsOfATotalOutsideItsEntriesCountToTheRest(): void
    {
        // A state of 40 allocations with two dispatch areas that lie completely within it (A and B, 16 each) and 8
        // allocations at hospital 1 from a dispatch area that also sends to another state. Those 8 are the rest of
        // the state and fail, so A, the smallest shown area (ties go to the lower id), is hidden: A and the 8 hold 24,
        // hospital 1 with 14 = 58 %.
        $entries = [1 => [1 => 6, 2 => 5, 3 => 5], 2 => [1 => 6, 2 => 5, 3 => 5]];
        $state = ['counts' => [1 => 20, 2 => 10, 3 => 10], 'entries' => [1, 2]];

        self::assertSame([1 => true], CatalogComplementarySuppression::hiddenEntries($entries, [$state]));
    }

    public function testAnEntryHiddenForOneTotalAlsoProtectsAnother(): void
    {
        // Indication A (16) is in groups G1 and G2. In G1, C (7) fails, so A is hidden for it. In G2, H (9) fails;
        // the rest of G2 is A and H (25 at 3 hospitals, hospital 1 with 15 = 60 %), which passes, so F (15) stays.
        $entries = [
            1 => [1 => 6, 2 => 5, 3 => 5],
            3 => [1 => 7],
            8 => [1 => 9],
            6 => [1 => 5, 2 => 5, 3 => 5],
        ];
        $groups = [self::total($entries, [1, 3]), self::total($entries, [1, 8, 6])];

        self::assertSame([1 => true, 3 => true, 8 => true], CatalogComplementarySuppression::hiddenEntries($entries, $groups));
    }

    public function testEntriesWithoutAllocationsInATotalAreIgnored(): void
    {
        // Member 9 of the group has no allocations, so it is no entry of the dimension.
        $entries = [1 => [1 => 6, 2 => 6, 3 => 6], 2 => [1 => 5, 2 => 5, 3 => 5]];
        $group = self::total($entries);
        $group['entries'][] = 9;

        self::assertSame([], CatalogComplementarySuppression::hiddenEntries($entries, [$group]));
    }

    /**
     * A total of whole entries, as an indication group or all allocations of a dimension.
     *
     * @param array<int, array<int, int>> $entries
     * @param list<int>|null              $ids     the entries of the total, all by default
     *
     * @return array{counts: array<int, int>, entries: list<int>}
     */
    private static function total(array $entries, ?array $ids = null): array
    {
        $ids ??= array_keys($entries);
        $counts = [];
        foreach ($ids as $id) {
            foreach ($entries[$id] as $hospitalId => $count) {
                $counts[$hospitalId] = ($counts[$hospitalId] ?? 0) + $count;
            }
        }

        return ['counts' => $counts, 'entries' => $ids];
    }
}
