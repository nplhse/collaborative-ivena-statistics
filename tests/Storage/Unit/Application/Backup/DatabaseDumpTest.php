<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Backup;

use App\Storage\Application\Backup\DatabaseDump;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseDumpTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, ?string}>
     */
    public static function executedMigrations(): iterable
    {
        yield 'no migrations' => [[], null];
        yield 'two migrations' => [['A\Version1', 'B\Version2'], 'B\Version2'];
    }

    /**
     * @param list<string> $executed
     */
    #[DataProvider('executedMigrations')]
    public function testTheLatestMigrationIsTheLastOneInOrder(array $executed, ?string $expected): void
    {
        $dump = new DatabaseDump('18', 'pg_dump 18', $executed, []);

        $latest = $dump->latestMigration();

        self::assertSame($expected, $latest);
    }
}
