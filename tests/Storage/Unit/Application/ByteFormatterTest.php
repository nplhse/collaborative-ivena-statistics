<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application;

use App\Storage\Application\ByteFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ByteFormatterTest extends TestCase
{
    /**
     * @return iterable<string, array{int, string}>
     */
    public static function sizes(): iterable
    {
        yield 'bytes' => [512, '512 B'];
        yield 'kilobytes' => [1536, '1.5 KB'];
        yield 'megabytes' => [5 * 1024 ** 2, '5.0 MB'];
        yield 'gigabytes' => [7_784_628_224, '7.25 GB'];
        yield 'terabytes' => [3 * 1024 ** 4, '3.00 TB'];
        yield 'beyond terabytes stays in TB' => [2048 * 1024 ** 4, '2048.00 TB'];
    }

    #[DataProvider('sizes')]
    public function testFormatsSizes(int $bytes, string $expected): void
    {
        $formatted = ByteFormatter::format($bytes);

        self::assertSame($expected, $formatted);
    }
}
