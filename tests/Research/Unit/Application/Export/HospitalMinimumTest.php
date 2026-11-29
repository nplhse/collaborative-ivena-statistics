<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Application\Export;

use App\Research\Application\Export\HospitalMinimum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reading the hospital IDs from the reserved column of an export query (ADR 045).
 */
final class HospitalMinimumTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, list<int>}>
     */
    public static function reservedValues(): iterable
    {
        yield 'an array with a duplicate' => ['{1,2,3,2}', [1, 2, 3]];
        yield 'one ID of a single case' => [7, [7]];
        yield 'an empty array' => ['{}', []];
        yield 'null' => [null, []];
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('reservedValues')]
    public function testHospitalIdsAreReadFromTheReservedColumn(mixed $value, array $expected): void
    {
        $ids = HospitalMinimum::parse($value);

        self::assertSame($expected, $ids);
    }
}
