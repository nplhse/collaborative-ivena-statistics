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
}
