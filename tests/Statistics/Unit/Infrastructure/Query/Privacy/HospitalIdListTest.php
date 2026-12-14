<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Infrastructure\Query\Privacy;

use App\Statistics\Infrastructure\Query\Privacy\HospitalBreakdown;
use App\Statistics\Infrastructure\Query\Privacy\HospitalIdList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HospitalIdListTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, list<int>}>
     */
    public static function aggregates(): iterable
    {
        yield 'null from an empty group' => [null, []];
        yield 'empty string' => ['', []];
        yield 'one id' => ['7', [7]];
        yield 'unsorted with duplicates' => ['12,3,12,5', [3, 5, 12]];
        yield 'non-digit parts are dropped' => ['4,x,-1,,9', [4, 9]];
        yield 'not a string' => [42, []];
    }

    /**
     * @param list<int> $expected
     */
    #[DataProvider('aggregates')]
    public function testParseGivesSortedUniqueIds(mixed $aggregate, array $expected): void
    {
        self::assertSame($expected, HospitalIdList::parse($aggregate));
    }

    public function testTheBreakdownGivesTheSortedHospitalsPerCell(): void
    {
        $ids = HospitalBreakdown::hospitalIds(['cpr' => [12 => 1, 3 => 4], 'shock' => []]);

        self::assertSame(['cpr' => [3, 12], 'shock' => []], $ids);
    }
}
