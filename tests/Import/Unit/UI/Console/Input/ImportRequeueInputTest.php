<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\UI\Console\Input;

use App\Import\UI\Console\Input\ImportRequeueInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportRequeueInputTest extends TestCase
{
    /**
     * @param list<int>|null $expected
     */
    #[DataProvider('onlyIdsProvider')]
    public function testOnlyIdListParsesTheCommaSeparatedOption(?string $onlyIds, ?array $expected): void
    {
        $input = new ImportRequeueInput();
        $input->onlyIds = $onlyIds;

        $ids = $input->onlyIdList();

        self::assertSame($expected, $ids);
    }

    /**
     * @return iterable<string, array{?string, list<int>|null}>
     */
    public static function onlyIdsProvider(): iterable
    {
        yield 'option missing' => [null, null];
        yield 'empty string' => ['', null];
        yield 'only whitespace' => ['   ', null];
        yield 'single id' => ['7', [7]];
        yield 'two ids keep their order' => ['12,5', [12, 5]];
        yield 'spaces around ids are trimmed' => [' 3 , 4 ', [3, 4]];
        yield 'letters, suffixes and empty tokens are skipped' => ['8,abc,8-x, ', [8]];
        yield 'repeated ids are kept' => ['8,8', [8, 8]];
        yield 'negative and decimal tokens are skipped' => ['-1,2.5,9', [9]];
        yield 'only invalid tokens give an empty list' => ['abc,,x', []];
    }
}
