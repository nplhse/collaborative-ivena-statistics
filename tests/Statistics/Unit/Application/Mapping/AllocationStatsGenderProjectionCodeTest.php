<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Mapping;

use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AllocationStatsGenderProjectionCodeTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, ?AllocationStatsGenderProjectionCode}>
     */
    public static function dbLetters(): iterable
    {
        yield 'M' => ['M', AllocationStatsGenderProjectionCode::Male];
        yield 'lower-case f' => ['f', AllocationStatsGenderProjectionCode::Female];
        yield 'lower-case x' => ['x', AllocationStatsGenderProjectionCode::Other];
        yield 'null' => [null, null];
        yield 'empty' => ['', null];
        yield 'unknown letter' => ['W', null];
    }

    #[DataProvider('dbLetters')]
    public function testMapsDbLetters(?string $letter, ?AllocationStatsGenderProjectionCode $expected): void
    {
        $code = AllocationStatsGenderProjectionCode::tryFromDbLetter($letter);

        self::assertSame($expected, $code);
    }

    public function testCodesAreStableInts(): void
    {
        self::assertSame([1, 2, 3], array_map(static fn (AllocationStatsGenderProjectionCode $code): int => $code->value, AllocationStatsGenderProjectionCode::cases()));
    }
}
