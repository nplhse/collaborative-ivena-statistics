<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit\Application\Service;

use App\Admin\Application\Service\ImportRejectionRate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportRejectionRateTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int, float, string}>
     */
    public static function rates(): iterable
    {
        yield 'nothing rejected' => [200, 0, 0.0, 'success'];
        yield '1 % is still green' => [200, 2, 1.0, 'success'];
        yield 'just above 1 %' => [1000, 11, 1.1, 'warning'];
        yield '5 % is still yellow' => [200, 10, 5.0, 'warning'];
        yield 'just above 5 %' => [1000, 51, 5.1, 'danger'];
    }

    #[DataProvider('rates')]
    public function testRateAndTone(int $rowsRead, int $rowsRejected, float $percent, string $tone): void
    {
        $rate = ImportRejectionRate::of($rowsRead, $rowsRejected);

        self::assertNotNull($rate);
        self::assertEqualsWithDelta($percent, $rate->percent, 0.0001);
        self::assertSame($tone, $rate->tone);
    }

    public function testNoRateWithoutRowsRead(): void
    {
        self::assertNull(ImportRejectionRate::of(0, 0));
        self::assertNull(ImportRejectionRate::of(null, null));
    }

    public function testMissingRejectedCountCountsAsNone(): void
    {
        self::assertSame('success', ImportRejectionRate::of(50, null)?->tone);
    }
}
