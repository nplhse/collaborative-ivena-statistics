<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\Explore\DataCatalog;

use App\Allocation\Application\Explore\DataCatalog\DataCatalogTimeZoneExamples;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DataCatalogTimeZoneExamplesTest extends TestCase
{
    /**
     * @param list<array{local: string, utc: string}> $expected
     */
    #[DataProvider('timeZoneProvider')]
    public function testShowsAWinterAndASummerTimeInUtc(string $timeZone, array $expected): void
    {
        self::assertSame($expected, DataCatalogTimeZoneExamples::for(new \DateTimeZone($timeZone)));
    }

    /**
     * @return array<string, array{timeZone: string, expected: list<array{local: string, utc: string}>}>
     */
    public static function timeZoneProvider(): array
    {
        return [
            'Berlin: one hour in winter, two in summer' => ['timeZone' => 'Europe/Berlin', 'expected' => [
                ['local' => '2026-01-15 14:30', 'utc' => '2026-01-15 13:30'],
                ['local' => '2026-07-01 14:30', 'utc' => '2026-07-01 12:30'],
            ]],
            'UTC: no offset' => ['timeZone' => 'UTC', 'expected' => [
                ['local' => '2026-01-15 14:30', 'utc' => '2026-01-15 14:30'],
                ['local' => '2026-07-01 14:30', 'utc' => '2026-07-01 14:30'],
            ]],
        ];
    }
}
