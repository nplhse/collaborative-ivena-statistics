<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Domain\Enum;

use App\Research\Domain\Enum\QueryKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The reserved column that carries the hospitals of a row (ADR 045).
 */
#[CoversClass(QueryKind::class)]
final class QueryKindTest extends TestCase
{
    /**
     * @return iterable<string, array{QueryKind, string}>
     */
    public static function kinds(): iterable
    {
        yield 'aggregated' => [QueryKind::Aggregated, '_hospital_ids'];
        yield 'single cases' => [QueryKind::SingleCases, '_hospital_id'];
    }

    #[DataProvider('kinds')]
    public function testEveryKindHasItsReservedColumn(QueryKind $kind, string $expected): void
    {
        $column = $kind->reservedColumn();

        self::assertSame($expected, $column);
    }
}
