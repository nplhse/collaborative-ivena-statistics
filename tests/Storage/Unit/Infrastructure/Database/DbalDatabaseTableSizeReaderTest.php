<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Infrastructure\Database;

use App\Storage\Application\DTO\DatabaseTableSize;
use App\Storage\Infrastructure\Database\DbalDatabaseTableSizeReader;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

/**
 * The checks around the query; the query itself runs against PostgreSQL in the integration test.
 */
final class DbalDatabaseTableSizeReaderTest extends TestCase
{
    #[DoesNotPerformAssertions]
    public function testPostgresIsSupported(): void
    {
        DbalDatabaseTableSizeReader::assertSupported(new PostgreSQLPlatform());
    }

    public function testOtherPlatformsAreNotSupported(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Table sizes are only supported on PostgreSQL.');

        DbalDatabaseTableSizeReader::assertSupported(new SQLitePlatform());
    }

    public function testMapsARow(): void
    {
        $row = ['table_schema' => 'public', 'table_name' => 'import', 'bytes' => '65536'];

        $size = DbalDatabaseTableSizeReader::toTableSize($row);

        self::assertEquals(new DatabaseTableSize('public', 'import', 65_536), $size);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformedRows(): iterable
    {
        yield 'no size' => [['table_schema' => 'public', 'table_name' => 'import', 'bytes' => null]];
        yield 'size not a number' => [['table_schema' => 'public', 'table_name' => 'import', 'bytes' => 'big']];
        yield 'no table name' => [['table_schema' => 'public', 'bytes' => '65536']];
        yield 'no schema' => [['table_schema' => null, 'table_name' => 'import', 'bytes' => '65536']];
    }

    /**
     * @param array<string, mixed> $row
     */
    #[DataProvider('malformedRows')]
    public function testRejectsAMalformedRow(array $row): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('PostgreSQL returned a malformed table size.');

        DbalDatabaseTableSizeReader::toTableSize($row);
    }
}
