<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application;

use App\Statistics\Application\StatisticsQueryValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;

final class StatisticsQueryValueTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, ?int}>
     */
    public static function intValues(): iterable
    {
        yield 'digits' => [['v' => '12'], 12];
        yield 'surrounding spaces' => [['v' => ' 7 '], 7];
        yield 'letters' => [['v' => 'abc'], null];
        yield 'decimal' => [['v' => '1.5'], null];
        yield 'empty' => [['v' => ''], null];
        yield 'negative' => [['v' => '-3'], -3];
        yield 'beyond int range' => [['v' => '12345678901'], null];
        yield 'integer value' => [['v' => 5], 5];
        yield 'array' => [['v' => ['1']], null];
        yield 'missing' => [[], null];
    }

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('intValues')]
    public function testIntReadsDigitsAndDropsEverythingElse(array $values, ?int $expected): void
    {
        $value = StatisticsQueryValue::int(new InputBag($values), 'v');

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{mixed, ?int}>
     */
    public static function positiveIntValues(): iterable
    {
        yield 'digits' => ['12', 12];
        yield 'surrounding spaces' => [' 7 ', 7];
        yield 'integer value' => [5, 5];
        yield 'zero' => ['0', null];
        yield 'negative' => ['-3', null];
        yield 'decimal' => ['1.5', null];
        yield 'exponent' => ['1e3', null];
        yield 'digits followed by letters' => ['12abc', null];
        yield 'largest accepted number' => ['999999999', 999999999];
        yield 'beyond the integer range' => ['99999999999', null];
        yield 'array' => [['1'], null];
        yield 'missing' => [null, null];
    }

    #[DataProvider('positiveIntValues')]
    public function testPositiveIntDropsEverythingButANumberAboveZero(mixed $value, ?int $expected): void
    {
        self::assertSame($expected, StatisticsQueryValue::parsePositiveInt($value));
        self::assertSame($expected, StatisticsQueryValue::positiveInt(new InputBag(['v' => $value]), 'v'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function boolValues(): iterable
    {
        yield 'one' => [['v' => '1'], true];
        yield 'true' => [['v' => 'true'], true];
        yield 'on' => [['v' => 'on'], true];
        yield 'zero' => [['v' => '0'], false];
        yield 'other text' => [['v' => 'abc'], false];
        yield 'array' => [['v' => ['1']], false];
        yield 'missing' => [[], false];
    }

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('boolValues')]
    public function testBoolReadsKnownSpellingsAndIsFalseOtherwise(array $values, bool $expected): void
    {
        $value = StatisticsQueryValue::bool(new InputBag($values), 'v');

        self::assertSame($expected, $value);
    }

    /**
     * @return iterable<string, array{string, ?bool}>
     */
    public static function optionalFlagValues(): iterable
    {
        yield 'one' => ['1', true];
        yield 'true' => ['true', true];
        yield 'TRUE with spaces' => [' TRUE ', true];
        yield 'zero' => ['0', false];
        yield 'false' => ['false', false];
        yield 'empty' => ['', null];
        yield 'on' => ['on', null];
        yield 'other text' => ['abc', null];
    }

    #[DataProvider('optionalFlagValues')]
    public function testOptionalFlagKnowsYesNoAndNothingElse(string $value, ?bool $expected): void
    {
        self::assertSame($expected, StatisticsQueryValue::optionalFlag($value));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function textValues(): iterable
    {
        yield 'text with spaces' => [' Unit A ', 'Unit A'];
        yield 'umlaut' => ['Übergabe', 'Übergabe'];
        yield 'invalid UTF-8' => ["\xFF", ''];
        yield 'NUL byte' => ["a\0b", ''];
        yield 'array' => [['a'], ''];
        yield 'missing' => [null, ''];
    }

    #[DataProvider('textValues')]
    public function testTextDropsWhatTheDatabaseCannotStore(mixed $value, string $expected): void
    {
        self::assertSame($expected, StatisticsQueryValue::text(new InputBag(['v' => $value]), 'v'));
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function dateValues(): iterable
    {
        yield 'date' => ['2026-03-01', '2026-03-01'];
        yield 'day that does not exist' => ['2026-02-31', null];
        yield 'year zero' => ['0000-01-01', null];
        yield 'relative date' => ['today', null];
        yield 'array' => [['2026-03-01'], null];
        yield 'missing' => [null, null];
    }

    #[DataProvider('dateValues')]
    public function testParseDateReadsCalendarDatesOnly(mixed $value, ?string $expected): void
    {
        self::assertSame($expected, StatisticsQueryValue::parseDate($value));
    }

    public function testAllowedValuesFallBackToTheDefault(): void
    {
        $query = new InputBag(['known' => 'name', 'unknown' => 'evil', 'array' => ['name'], 'size' => '50', 'other_size' => '7', 'order' => 'ASC', 'bad_order' => 'up']);

        self::assertSame('name', StatisticsQueryValue::oneOf($query, 'known', ['count', 'name'], 'count'));
        self::assertSame('count', StatisticsQueryValue::oneOf($query, 'unknown', ['count', 'name'], 'count'));
        self::assertSame('count', StatisticsQueryValue::oneOf($query, 'array', ['count', 'name'], 'count'));
        self::assertSame(50, StatisticsQueryValue::intOneOf($query, 'size', [25, 50], 25));
        self::assertSame(25, StatisticsQueryValue::intOneOf($query, 'other_size', [25, 50], 25));
        self::assertSame('asc', StatisticsQueryValue::sortDirection($query, 'order', 'desc'));
        self::assertSame('desc', StatisticsQueryValue::sortDirection($query, 'bad_order', 'desc'));
    }
}
