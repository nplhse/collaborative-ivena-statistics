<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Domain;

use App\Shared\Domain\DatabaseId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseIdTest extends TestCase
{
    /** @return iterable<string, array{mixed, ?int, bool}> */
    public static function values(): iterable
    {
        yield 'number' => [42, 42, false];
        yield 'digits' => ['42', 42, false];
        yield 'largest id' => ['2147483647', 2147483647, false];
        yield 'one above the largest id' => ['2147483648', null, true];
        yield 'number above the largest id' => [2147483648, null, true];
        yield 'above the range of PHP integers' => ['99999999999999999999999', null, true];
        yield 'zero' => ['0', null, false];
        yield 'negative' => ['-5', null, false];
        yield 'text' => ['none', null, false];
        yield 'empty' => ['', null, false];
        yield 'missing' => [null, null, false];
    }

    #[DataProvider('values')]
    public function testOnlyNumbersInTheRangeOfTheDatabaseAreIds(mixed $value, ?int $id, bool $exceedsRange): void
    {
        self::assertSame($id, DatabaseId::fromInput($value));
        self::assertSame($exceedsRange, DatabaseId::exceedsRange($value));
    }
}
