<?php

declare(strict_types=1);

namespace App\Tests\Storage\Integration\Infrastructure\Database;

use App\Storage\Application\DTO\DatabaseTableSize;
use App\Storage\Infrastructure\Database\DbalDatabaseTableSizeReader;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;

/**
 * The query against PostgreSQL; the platform check and the row mapping are unit tests.
 */
final class DbalDatabaseTableSizeReaderTest extends DatabaseKernelTestCase
{
    public function testReadsTheLargestTablesFirst(): void
    {
        self::bootKernel();

        $tables = new DbalDatabaseTableSizeReader(self::getContainer()->get(Connection::class))->largestTables(5);

        self::assertCount(5, $tables);
        $sizes = array_map(static fn (DatabaseTableSize $table): int => $table->bytes, $tables);
        $sorted = $sizes;
        rsort($sorted);
        self::assertSame($sorted, $sizes);
        self::assertNotContains('pg_catalog', array_map(static fn (DatabaseTableSize $table): string => $table->schema, $tables));
    }
}
