<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\DTO;

use App\Storage\Application\DTO\DatabaseTableSize;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseTableSizeTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function tables(): iterable
    {
        yield 'public schema is left out' => ['public', 'import', 'import'];
        yield 'other schema is named' => ['audit', 'entry', 'audit.entry'];
    }

    #[DataProvider('tables')]
    public function testNamesTheTable(string $schema, string $table, string $expected): void
    {
        $size = new DatabaseTableSize($schema, $table, 500);

        $name = $size->name();

        self::assertSame($expected, $name);
    }
}
