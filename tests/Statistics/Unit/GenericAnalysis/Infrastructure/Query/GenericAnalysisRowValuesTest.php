<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\GenericAnalysis\Infrastructure\Query;

use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericAnalysisRowValues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GenericAnalysisRowValuesTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, int|float|null}>
     */
    public static function metricValues(): iterable
    {
        yield 'null' => [null, null];
        yield 'integer' => [7, 7];
        yield 'float' => [20.5, 20.5];
        yield 'integer string' => ['3', 3];
        yield 'decimal string' => ['12.50', 12.5];
        yield 'non-numeric string' => ['n/a', null];
        yield 'boolean' => [true, null];
    }

    #[DataProvider('metricValues')]
    public function testMetricKeepsNumbersAndReadsNumericStrings(mixed $raw, int|float|null $expected): void
    {
        $value = GenericAnalysisRowValues::metric($raw);

        self::assertSame($expected, $value);
    }

    /**
     * Integers become floats here; #2119 asks whether that is intended.
     *
     * @return iterable<string, array{mixed, int|string|float|null}>
     */
    public static function bucketValues(): iterable
    {
        yield 'null' => [null, null];
        yield 'true' => [true, 1];
        yield 'false' => [false, 0];
        yield 'integer' => [3, 3.0];
        yield 'float' => [2.5, 2.5];
        yield 'integer string' => ['3', 3];
        yield 'decimal string' => ['12.5', 12.5];
        yield 'text' => ['others', 'others'];
    }

    #[DataProvider('bucketValues')]
    public function testBucketNormalizesDriverValues(mixed $raw, int|string|float|null $expected): void
    {
        $value = GenericAnalysisRowValues::bucket($raw);

        self::assertSame($expected, $value);
    }
}
