<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Retention;

use App\Import\Application\Retention\RawDataRetentionPeriod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The retention period of import raw data (#1574) is a number and a unit; the cutoff lies that far before "now".
 */
final class RawDataRetentionPeriodTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function periods(): iterable
    {
        yield '12 months' => ['12M', '12M', '2027-03-01 12:00'];
        yield '90 days' => ['90D', '90D', '2027-12-02 12:00'];
        yield '6 weeks' => ['6w', '6W', '2028-01-19 12:00'];
        yield '1 year, with spaces' => [' 1Y ', '1Y', '2027-03-01 12:00'];
    }

    #[DataProvider('periods')]
    public function testTheCutoffLiesThePeriodBeforeNow(string $value, string $normalized, string $cutoff): void
    {
        $period = RawDataRetentionPeriod::fromString($value);

        self::assertSame(
            [$normalized, $cutoff],
            [$period->toString(), $period->cutoff(new \DateTimeImmutable('2028-03-01 12:00'))->format('Y-m-d H:i')],
        );
    }

    /** @return iterable<string, array{string}> */
    public static function invalid(): iterable
    {
        yield 'empty' => [''];
        yield 'number only' => ['12'];
        yield 'zero' => ['0M'];
        yield 'ISO with P' => ['P12M'];
        yield 'hours' => ['12H'];
    }

    #[DataProvider('invalid')]
    public function testOtherValuesAreRefused(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);

        RawDataRetentionPeriod::fromString($value);
    }
}
