<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Doubles;

use App\Import\Application\Contracts\RowReaderInterface;
use App\Tests\Import\Contract\RowReaderContract;
use App\Tests\Import\Doubles\InMemoryRowReader;
use PHPUnit\Framework\Attributes\CoversNothing;

#[CoversNothing]
final class InMemoryRowReaderTest extends RowReaderContract
{
    public function testFromAssocRowsTakesTheHeaderFromTheFirstRow(): void
    {
        $reader = InMemoryRowReader::fromAssocRows([
            ['geschlecht' => 'W', 'alter' => '74'],
            ['geschlecht' => 'M', 'alter' => '65'],
        ]);

        $header = $reader->header();

        self::assertSame(['geschlecht', 'alter'], $header);
    }

    public function testFromAssocRowsYieldsTheRowsAsGiven(): void
    {
        $reader = InMemoryRowReader::fromAssocRows([
            ['geschlecht' => 'W', 'alter' => '74'],
            ['geschlecht' => 'M', 'alter' => '65'],
        ]);

        $rows = iterator_to_array($reader->rowsAssoc(), false);

        self::assertSame([['geschlecht' => 'W', 'alter' => '74'], ['geschlecht' => 'M', 'alter' => '65']], $rows);
    }

    public function testFromAssocRowsWithoutRowsHasAnEmptyHeader(): void
    {
        $reader = InMemoryRowReader::fromAssocRows([]);

        $header = $reader->header();

        self::assertSame([], $header);
    }

    public function testWithoutHeaderLineThereIsNoHeader(): void
    {
        $reader = new InMemoryRowReader(null, [['1', '2']]);

        $header = $reader->header();

        self::assertNull($header);
    }

    public function testAssociativeRowsNeedAHeader(): void
    {
        $reader = new InMemoryRowReader(null, [['1', '2']]);

        $this->expectException(\RuntimeException::class);

        iterator_to_array($reader->rowsAssoc(), false);
    }

    #[\Override]
    protected function reader(array $rawHeader, array $rows): RowReaderInterface
    {
        return new InMemoryRowReader($rawHeader, $rows);
    }
}
