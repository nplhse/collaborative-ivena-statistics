<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit\Application\Service;

use App\Admin\Application\Service\HospitalPermissionLabelFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The permission column of the hospital access grants (View = 1, Statistics = 2, Import = 4, Export = 8,
 * Benchmarking = 16; Statistics and the others only count together with View).
 */
final class HospitalPermissionLabelFormatterTest extends TestCase
{
    #[DataProvider('masks')]
    public function testTheMaskIsListedByPermissionName(int $mask, string $expected): void
    {
        self::assertSame($expected, HospitalPermissionLabelFormatter::formatMask($mask));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function masks(): iterable
    {
        yield 'no permission' => [0, '—'];
        yield 'view only' => [1, 'View'];
        yield 'view and statistics' => [3, 'View, Statistics'];
        yield 'statistics without view' => [2, '—'];
        yield 'everything, in the order of the form' => [31, 'View, Statistics, Benchmarking, Import, Export'];
    }
}
