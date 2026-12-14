<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Mapping;

use App\Statistics\Application\Mapping\AllocationStatsUrgencyProjectionCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AllocationStatsUrgencyProjectionCodeTest extends TestCase
{
    /**
     * @return iterable<string, array{int|string|null, ?AllocationStatsUrgencyProjectionCode}>
     */
    public static function dbValues(): iterable
    {
        yield 'int 1' => [1, AllocationStatsUrgencyProjectionCode::Emergency];
        yield 'string 2' => ['2', AllocationStatsUrgencyProjectionCode::Inpatient];
        yield 'zero' => [0, null];
        yield 'four' => [4, null];
        yield 'null' => [null, null];
    }

    #[DataProvider('dbValues')]
    public function testMapsDbValuesOneToThree(int|string|null $value, ?AllocationStatsUrgencyProjectionCode $expected): void
    {
        $code = AllocationStatsUrgencyProjectionCode::tryFromDbValue($value);

        self::assertSame($expected, $code);
    }

    public function testCodesAreStableInts(): void
    {
        self::assertSame([1, 2, 3], array_map(static fn (AllocationStatsUrgencyProjectionCode $code): int => $code->value, AllocationStatsUrgencyProjectionCode::cases()));
    }
}
