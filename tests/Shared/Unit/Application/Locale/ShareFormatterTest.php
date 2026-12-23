<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Application\Locale;

use App\Shared\Application\Locale\LocaleNumberFormat;
use App\Shared\Application\Locale\ShareFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * #2998: the cases in tests/Fixtures/NumberFormat/cases.json hold for PHP and for assets/lib/format-number.js.
 */
final class ShareFormatterTest extends TestCase
{
    /**
     * @return iterable<string, array{string, float, string, string}>
     */
    public static function sharedCases(): iterable
    {
        /** @var array{share: list<array{value: float, de: string, en: string}>, shareShort: list<array{value: float, de: string, en: string}>, count: list<array{value: float, de: string, en: string}>, factor: list<array{value: float, de: string, en: string}>} $cases */
        $cases = json_decode((string) file_get_contents(\dirname(__DIR__, 4).'/Fixtures/NumberFormat/cases.json'), true, flags: \JSON_THROW_ON_ERROR);

        foreach (['share', 'shareShort', 'count', 'factor'] as $kind) {
            foreach ($cases[$kind] as $case) {
                foreach (['de', 'en'] as $locale) {
                    yield \sprintf('%s %s %s', $kind, $case['value'], $locale) => [$kind, (float) $case['value'], $locale, $case[$locale]];
                }
            }
        }
    }

    #[DataProvider('sharedCases')]
    public function testTheSharedCases(string $kind, float $value, string $locale, string $expected): void
    {
        $actual = match ($kind) {
            'share', 'shareShort' => $this->formatter()->format($value, $locale, short: true),
            'count' => LocaleNumberFormat::count($value, $locale),
            default => LocaleNumberFormat::factor($value, $locale),
        };

        self::assertSame($expected, $actual);
    }

    public function testTheLongFormNamesTheLimitInWords(): void
    {
        self::assertSame("number.share.below 0,1\u{00A0}%", $this->formatter()->format(0.04, 'de'));
        self::assertSame('number.share.above 99.9%', $this->formatter()->format(99.96, 'en'));
    }

    public function testAWholeShareCanDropItsZeroDecimal(): void
    {
        // KPI cards (#2998): "25 %" instead of "25,0 %"; a share with a decimal and the limits stay as they are.
        self::assertSame("25\u{00A0}%", $this->formatter()->format(25.0, 'de', dropZeroFraction: true));
        self::assertSame('100%', $this->formatter()->format(100.0, 'en', dropZeroFraction: true));
        self::assertSame("12,3\u{00A0}%", $this->formatter()->format(12.25, 'de', dropZeroFraction: true));
        self::assertSame("number.share.below 0,1\u{00A0}%", $this->formatter()->format(0.04, 'de', dropZeroFraction: true));
        self::assertSame("25,0\u{00A0}%", $this->formatter()->format(25.0, 'de'));
    }

    public function testAnExactShareIsTheSameInTheLongForm(): void
    {
        self::assertSame("0,0\u{00A0}%", $this->formatter()->format(0.0, 'de'));
        self::assertSame('100.0%', $this->formatter()->format(100.0, 'en'));
    }

    private function formatter(): ShareFormatter
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id, array $parameters): string => $id.' '.$parameters['share'],
        );

        return new ShareFormatter($translator);
    }
}
