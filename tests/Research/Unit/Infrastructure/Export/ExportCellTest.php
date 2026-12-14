<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Infrastructure\Export;

use App\Research\Infrastructure\Export\ExportCell;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How a value of a result row is written to the CSV file of an export (ADR 045): numbers stay as they are, text is
 * protected against formulas (#1690). Running the queries is tested with the database.
 */
final class ExportCellTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function values(): iterable
    {
        yield 'null' => [null, ''];
        yield 'true' => [true, 'true'];
        yield 'false' => [false, 'false'];
        yield 'an integer' => [42, '42'];
        yield 'a float' => [1.5, '1.5'];
        yield 'a numeric string' => ['17', '17'];
        yield 'a negative numeric string' => ['-3.5', '-3.5'];
        yield 'plain text' => ['Rural', 'Rural'];
        yield 'an empty string' => ['', ''];
        yield 'text starting with =' => ['=SUM(A1:A2)', "'=SUM(A1:A2)"];
        yield 'text starting with +' => ['+49 69', "'+49 69"];
        yield 'text starting with -' => ['-cmd', "'-cmd"];
        yield 'text starting with @' => ['@user', "'@user"];
        yield 'an array as JSON' => [[1, 'a'], '[1,"a"]'];
        yield 'an array whose JSON starts with a formula sign' => [['=x'], '["=x"]'];
    }

    #[DataProvider('values')]
    public function testAValueBecomesTheTextOfItsCell(mixed $value, string $expected): void
    {
        $cell = ExportCell::text($value);

        self::assertSame($expected, $cell);
    }
}
