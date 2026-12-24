<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Application\Locale;

use App\Shared\Application\Locale\LocaleNumberFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * #1242, #1608: only the separators follow the locale; the digits are those of number_format() before.
 */
final class LocaleNumberFormatTest extends TestCase
{
    /**
     * @return iterable<string, array{float, string, bool, string}>
     */
    public static function percents(): iterable
    {
        yield 'German share' => [15.9, 'de', false, "15,9\u{00A0}%"];
        yield 'English share' => [15.9, 'en', false, '15.9%'];
        yield 'German increase' => [2.5, 'de', true, "+2,5\u{00A0}%"];
        yield 'German decrease' => [-1.7, 'de', true, "-1,7\u{00A0}%"];
        yield 'zero counts as no decrease' => [0.0, 'de', true, "+0,0\u{00A0}%"];
        yield 'rounds half up like number_format' => [12.25, 'de', false, "12,3\u{00A0}%"];
        yield 'tiny negative rounds to plus zero' => [-0.04, 'en', true, '+0.0%'];
    }

    #[DataProvider('percents')]
    public function testPercent(float $value, string $locale, bool $signed, string $expected): void
    {
        self::assertSame($expected, LocaleNumberFormat::percent($value, 1, $locale, $signed));
    }

    public function testDecimalGroupsThousandsByLocale(): void
    {
        self::assertSame('1.234,5', LocaleNumberFormat::decimal(1234.5, 1, 'de'));
        self::assertSame('1,234.5', LocaleNumberFormat::decimal(1234.5, 1, 'en'));
    }
}
