<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Infrastructure\Database;

use App\Storage\Infrastructure\Database\DbalDatabaseSizeReader;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

/**
 * The checks around the query; the query itself runs against PostgreSQL in the integration test.
 */
final class DbalDatabaseSizeReaderTest extends TestCase
{
    #[DoesNotPerformAssertions]
    public function testPostgresIsSupported(): void
    {
        DbalDatabaseSizeReader::assertSupported(new PostgreSQLPlatform());
    }

    public function testOtherPlatformsAreNotSupported(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('Database size is only supported on PostgreSQL.');

        DbalDatabaseSizeReader::assertSupported(new SQLitePlatform());
    }

    /**
     * @return iterable<string, array{mixed, int}>
     */
    public static function sizes(): iterable
    {
        yield 'numeric string' => ['8519680', 8_519_680];
        yield 'integer' => [8_519_680, 8_519_680];
    }

    #[DataProvider('sizes')]
    public function testReadsTheReportedSize(mixed $value, int $expected): void
    {
        $bytes = DbalDatabaseSizeReader::toBytes($value);

        self::assertSame($expected, $bytes);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function missingSizes(): iterable
    {
        yield 'no row' => [false];
        yield 'null' => [null];
        yield 'not a number' => ['many'];
    }

    #[DataProvider('missingSizes')]
    public function testRejectsAMissingSize(mixed $value): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageIsOrContains('PostgreSQL did not report a database size.');

        DbalDatabaseSizeReader::toBytes($value);
    }
}
