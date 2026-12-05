<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\Mapping;

use App\Statistics\Application\Mapping\AllocationStatsTransportTypeProjectionCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AllocationStatsTransportTypeProjectionCodeTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, ?AllocationStatsTransportTypeProjectionCode}>
     */
    public static function dbLetters(): iterable
    {
        yield 'G' => ['G', AllocationStatsTransportTypeProjectionCode::Ground];
        yield 'lower-case a' => ['a', AllocationStatsTransportTypeProjectionCode::Air];
        yield 'null' => [null, null];
        yield 'empty' => ['', null];
        yield 'unknown letter' => ['X', null];
    }

    #[DataProvider('dbLetters')]
    public function testMapsDbLetters(?string $letter, ?AllocationStatsTransportTypeProjectionCode $expected): void
    {
        $code = AllocationStatsTransportTypeProjectionCode::tryFromDbLetter($letter);

        self::assertSame($expected, $code);
    }

    public function testCodesAreStableInts(): void
    {
        self::assertSame([1, 2], array_map(static fn (AllocationStatsTransportTypeProjectionCode $code): int => $code->value, AllocationStatsTransportTypeProjectionCode::cases()));
    }
}
