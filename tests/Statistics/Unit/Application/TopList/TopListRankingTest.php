<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\TopList;

use App\Statistics\Application\TopList\TopListLimit;
use App\Statistics\Application\TopList\TopListRanking;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TopListRankingTest extends TestCase
{
    public function testFromAggregatesTruncatesAllSafetyCap(): void
    {
        $rows = [];
        for ($i = 1; $i <= TopListLimit::ALL_SAFETY_CAP + 5; ++$i) {
            $rows[] = ['label' => 'Item '.$i, 'count' => 100 - ($i % 50), 'entityId' => $i];
        }

        $ranking = TopListRanking::fromAggregates($rows, 1000, TopListLimit::ALL_SAFETY_CAP);

        self::assertTrue($ranking->truncated);
        self::assertSame(TopListLimit::ALL_SAFETY_CAP, $ranking->count());
        self::assertSame(1, $ranking->rows[0]->rank);
        self::assertSame(TopListLimit::ALL_SAFETY_CAP, $ranking->rows[TopListLimit::ALL_SAFETY_CAP - 1]->rank);
    }

    public function testFromAggregatesWithExactlyTheSafetyCapIsCompleteAndNotTruncated(): void
    {
        $rows = [];
        for ($i = 1; $i <= TopListLimit::ALL_SAFETY_CAP; ++$i) {
            $rows[] = ['label' => 'Item '.$i, 'count' => 1, 'entityId' => $i];
        }

        $ranking = TopListRanking::fromAggregates($rows, TopListLimit::ALL_SAFETY_CAP, TopListLimit::ALL_SAFETY_CAP);

        self::assertFalse($ranking->truncated);
        self::assertTrue($ranking->complete);
        self::assertSame(TopListLimit::ALL_SAFETY_CAP, $ranking->count());
    }

    /**
     * @return iterable<string, array{int, int, bool, int}>
     */
    public static function rowsAndLimits(): iterable
    {
        yield 'fewer values than the limit' => [3, 4, true, 3];
        yield 'exactly as many values as the limit' => [4, 4, true, 4];
        yield 'one value more than the limit' => [5, 4, false, 4];
    }

    #[DataProvider('rowsAndLimits')]
    public function testFromAggregatesShowsAtMostTheLimitAndIsCompleteOnlyWithoutFurtherValues(int $fetchedRows, int $limit, bool $complete, int $shownRows): void
    {
        $rows = [];
        for ($i = 1; $i <= $fetchedRows; ++$i) {
            $rows[] = ['label' => 'Item '.$i, 'count' => 10 - $i, 'entityId' => $i];
        }

        $ranking = TopListRanking::fromAggregates($rows, 100, $limit);

        self::assertSame($complete, $ranking->complete);
        self::assertFalse($ranking->truncated);
        self::assertSame($shownRows, $ranking->count());
    }

    public function testPageSliceKeepsOriginalRanks(): void
    {
        $ranking = TopListRanking::fromAggregates([
            ['label' => 'A', 'count' => 10, 'entityId' => 1],
            ['label' => 'B', 'count' => 9, 'entityId' => 2],
            ['label' => 'C', 'count' => 8, 'entityId' => 3],
        ], 27, 25);

        $page = $ranking->pageSlice(2, 2);

        self::assertCount(1, $page->rows);
        self::assertSame('C', $page->rows[0]->label);
        self::assertSame(3, $page->rows[0]->rank);
        self::assertFalse($page->truncated);
    }

    public function testFromAggregatesLocalizesUnknownAndEmptyLabels(): void
    {
        $ranking = TopListRanking::fromAggregates([
            ['label' => 'Unknown', 'count' => 10],
            ['label' => '', 'count' => 5, 'entityId' => 1],
            ['label' => 'Kardiologie', 'count' => 3, 'entityId' => 2],
        ], 18, 25, 'Unbekannt');

        self::assertSame('Unbekannt', $ranking->rows[0]->label);
        self::assertSame('Unbekannt', $ranking->rows[1]->label);
        self::assertSame('Kardiologie', $ranking->rows[2]->label);
    }
}
