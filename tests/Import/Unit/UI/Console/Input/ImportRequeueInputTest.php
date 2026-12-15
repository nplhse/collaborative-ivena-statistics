<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\UI\Console\Input;

use App\Import\UI\Console\Input\ImportRequeueInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportRequeueInputTest extends TestCase
{
    /**
     * @param list<string>   $values
     * @param list<int>|null $expected
     */
    #[DataProvider('importOptions')]
    public function testImportIdsKeepTheGivenOrder(array $values, ?array $expected): void
    {
        $input = new ImportRequeueInput();
        $input->import = $values;

        self::assertSame($expected, $input->importIds());
    }

    /**
     * @return iterable<string, array{list<string>, list<int>|null}>
     */
    public static function importOptions(): iterable
    {
        yield 'option missing' => [[], null];
        yield 'single id' => [['7'], [7]];
        yield 'two ids keep their order' => [['12', '5'], [12, 5]];
        yield 'spaces around an id are trimmed' => [[' 3 '], [3]];
        yield 'repeated ids are kept' => [['8', '8'], [8, 8]];
        yield 'a comma-separated value' => [['12,5', '7'], [12, 5, 7]];
        yield 'spaces around comma-separated ids' => [[' 3 , 4 '], [3, 4]];
    }

    #[DataProvider('valuesThatAreNoId')]
    public function testValuesThatAreNoIdAreRejected(string $value): void
    {
        $input = new ImportRequeueInput();
        $input->import = ['4', $value];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('--import expects IDs of imports, not "');

        $input->importIds();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function valuesThatAreNoId(): iterable
    {
        yield 'letters' => ['abc'];
        yield 'an empty token in a list' => ['8,,9'];
        yield 'negative' => ['-1'];
        yield 'decimal' => ['2.5'];
        yield 'zero' => ['0'];
        yield 'empty' => [' '];
    }
}
