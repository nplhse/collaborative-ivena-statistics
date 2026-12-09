<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Infrastructure\Query;

use App\Statistics\Infrastructure\Query\GroupingSetMask;
use PHPUnit\Framework\TestCase;

/**
 * GROUPING(a, b, c): the first key is the highest bit, a bit is 1 when the set does not group by that key (#2316).
 */
final class GroupingSetMaskTest extends TestCase
{
    public function testEachSetGetsTheBitsOfTheKeysItLeavesOut(): void
    {
        $keys = ['a', 'b', 'c'];

        self::assertSame(0b011, GroupingSetMask::of($keys, ['a']));
        self::assertSame(0b101, GroupingSetMask::of($keys, ['b']));
        self::assertSame(0b110, GroupingSetMask::of($keys, ['c']));
        self::assertSame(0b010, GroupingSetMask::of($keys, ['c', 'a']));
        self::assertSame(0b000, GroupingSetMask::of($keys, ['a', 'b', 'c']));
        self::assertSame(0b111, GroupingSetMask::of($keys, []));
    }

    public function testAKeyOutsideGroupingIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        GroupingSetMask::of(['a', 'b'], ['x']);
    }
}
