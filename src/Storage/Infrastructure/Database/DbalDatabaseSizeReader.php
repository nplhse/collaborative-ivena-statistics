<?php

declare(strict_types=1);

namespace App\Storage\Infrastructure\Database;

use App\Storage\Application\Contract\DatabaseSizeReaderInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * pg_database_size() of the current database. Other platforms are not supported and report a failure,
 * so the measurement marks the database as unavailable instead of counting 0.
 *
 * @psalm-suppress UnusedClass Wired via #[AsAlias] for DatabaseSizeReaderInterface.
 */
#[AsAlias(DatabaseSizeReaderInterface::class)]
final readonly class DbalDatabaseSizeReader implements DatabaseSizeReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function bytes(): int
    {
        self::assertSupported($this->connection->getDatabasePlatform());

        return self::toBytes($this->connection->fetchOne('SELECT pg_database_size(current_database())'));
    }

    /**
     * @throws \RuntimeException on any platform other than PostgreSQL
     */
    public static function assertSupported(AbstractPlatform $platform): void
    {
        if (!$platform instanceof PostgreSQLPlatform) {
            throw new \RuntimeException('Database size is only supported on PostgreSQL.');
        }
    }

    /**
     * @throws \RuntimeException when PostgreSQL returned no size
     */
    public static function toBytes(mixed $bytes): int
    {
        if (!is_numeric($bytes)) {
            throw new \RuntimeException('PostgreSQL did not report a database size.');
        }

        return (int) $bytes;
    }
}
