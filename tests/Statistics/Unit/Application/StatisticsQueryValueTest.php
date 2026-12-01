<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application;

use App\Statistics\Application\StatisticsQueryValue;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;

final class StatisticsQueryValueTest extends TestCase
{
    public function testIntReadsDigitsAndDropsEverythingElse(): void
    {
        $query = new InputBag(['a' => '12', 'b' => ' 7 ', 'c' => 'abc', 'd' => '1.5', 'e' => '', 'f' => '-3', 'g' => '12345678901']);

        self::assertSame(
            [12, 7, null, null, null, -3, null, null],
            array_map(static fn (string $key): ?int => StatisticsQueryValue::int($query, $key), ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'missing']),
        );
    }

    public function testIntKeepsAnIntegerValue(): void
    {
        self::assertSame(5, StatisticsQueryValue::int(new InputBag(['page' => 5]), 'page'));
    }

    public function testIntDropsArrayValues(): void
    {
        self::assertNull(StatisticsQueryValue::int(new InputBag(['page' => ['1']]), 'page'));
    }

    public function testBoolReadsKnownSpellingsAndIsFalseOtherwise(): void
    {
        $query = new InputBag(['a' => '1', 'b' => 'true', 'c' => 'on', 'd' => '0', 'e' => 'abc', 'f' => ['1']]);

        self::assertSame(
            [true, true, true, false, false, false, false],
            array_map(static fn (string $key): bool => StatisticsQueryValue::bool($query, $key), ['a', 'b', 'c', 'd', 'e', 'f', 'missing']),
        );
    }
}
