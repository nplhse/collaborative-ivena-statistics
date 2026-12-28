<?php

declare(strict_types=1);

namespace App\Tests\Kpi\Unit\Application\Service;

use App\Kpi\Application\Service\KpiPeriod;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(KpiPeriod::class)]
final class KpiPeriodTest extends TestCase
{
    #[DataProvider('provideQueries')]
    public function testFromQueryAcceptsOnlyTheOfferedPeriods(string $query, KpiPeriod $expected): void
    {
        self::assertSame($expected, KpiPeriod::fromQuery($query));
    }

    /**
     * @return iterable<string, array{string, KpiPeriod}>
     */
    public static function provideQueries(): iterable
    {
        yield '30' => ['30', KpiPeriod::Days30];
        yield '90' => ['90', KpiPeriod::Days90];
        yield '365' => ['365', KpiPeriod::Days365];
        yield 'all' => ['all', KpiPeriod::All];
        yield 'empty falls back to 30' => ['', KpiPeriod::Days30];
        yield 'not offered falls back to 30' => ['7', KpiPeriod::Days30];
        yield 'not a period falls back to 30' => ['ALL', KpiPeriod::Days30];
    }

    public function testAllDataHasNoFixedLength(): void
    {
        self::assertSame([30, 90, 365, null], array_map(static fn (KpiPeriod $period): ?int => $period->days(), KpiPeriod::cases()));
    }
}
