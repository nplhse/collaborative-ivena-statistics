<?php

declare(strict_types=1);

namespace App\Tests\Storage\Integration\Infrastructure\Database;

use App\Storage\Infrastructure\Database\DbalDatabaseSizeReader;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;

/**
 * The query against PostgreSQL; the platform check and the result check are unit tests.
 */
final class DbalDatabaseSizeReaderTest extends DatabaseKernelTestCase
{
    public function testReadsThePostgresDatabaseSize(): void
    {
        self::bootKernel();

        $bytes = new DbalDatabaseSizeReader(self::getContainer()->get(Connection::class))->bytes();

        self::assertGreaterThan(1024 * 1024, $bytes);
    }
}
