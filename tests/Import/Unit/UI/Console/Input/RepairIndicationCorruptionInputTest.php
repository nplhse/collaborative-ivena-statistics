<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\UI\Console\Input;

use App\Import\UI\Console\Input\RepairIndicationCorruptionInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RepairIndicationCorruptionInputTest extends TestCase
{
    #[DataProvider('validSinceProvider')]
    public function testSinceDateParsesAValidDateAtMidnight(string $since, string $expected): void
    {
        $input = new RepairIndicationCorruptionInput();
        $input->since = $since;

        $date = $input->sinceDate();

        self::assertInstanceOf(\DateTimeImmutable::class, $date);
        self::assertSame($expected, $date->format('Y-m-d H:i:s'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validSinceProvider(): iterable
    {
        yield 'default cutoff' => ['2025-05-01', '2025-05-01 00:00:00'];
        yield 'leap day' => ['2024-02-29', '2024-02-29 00:00:00'];
    }

    #[DataProvider('invalidSinceProvider')]
    public function testSinceDateRejectsAnInvalidDate(string $since): void
    {
        $input = new RepairIndicationCorruptionInput();
        $input->since = $since;

        $date = $input->sinceDate();

        self::assertNull($date);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidSinceProvider(): iterable
    {
        yield 'free text' => ['not-a-date'];
        yield 'day that overflows the month' => ['2025-02-30'];
        yield 'leap day in a common year' => ['2025-02-29'];
        yield 'month 13' => ['2025-13-01'];
        yield 'date with time' => ['2025-05-01 10:00'];
        yield 'german order' => ['01.05.2025'];
        yield 'empty' => [''];
    }
}
