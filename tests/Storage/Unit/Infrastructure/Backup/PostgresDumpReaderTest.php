<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Infrastructure\Backup;

use App\Storage\Infrastructure\Backup\PostgresDumpReader;
use App\Storage\Infrastructure\Backup\PostgresTools;
use PHPUnit\Framework\TestCase;

/**
 * Parses `pg_restore --list` output; pg_restore itself is replaced, because CI has no client tools that match the
 * server version.
 */
final class PostgresDumpReaderTest extends TestCase
{
    private const string TOC = <<<'TOC'
        ;
        ; Archive created at 2026-11-20 18:38:24 UTC
        ;     Format: CUSTOM
        ;
        218; 1259 13775998 TABLE public user app
        4973; 0 13776023 TABLE DATA public user app
        4985; 0 13776150 TABLE DATA public allocation app
        5012; 0 13776889 TABLE DATA public allocation_stats_projection app
        6001; 0 13779999 MATERIALIZED VIEW DATA public mv_allocation_daily app
        ;5000; 0 13779998 TABLE DATA public commented_out app
        TOC;

    public function testListsTheTablesWithDataSortedByName(): void
    {
        $tools = $this->createStub(PostgresTools::class);
        $tools->method('listDump')->willReturnMap([['/backups/x/database.dump', self::TOC]]);
        $reader = new PostgresDumpReader($tools);

        $tables = $reader->tables('/backups/x/database.dump');

        self::assertSame(['allocation', 'allocation_stats_projection', 'user'], $tables);
    }

    public function testPreflightReturnsTheVersionOfPgRestore(): void
    {
        $tools = $this->createStub(PostgresTools::class);
        $tools->method('version')->willReturnMap([['pg_restore', 'pg_restore (PostgreSQL) 18.4']]);
        $reader = new PostgresDumpReader($tools);

        $version = $reader->preflight();

        self::assertSame('pg_restore (PostgreSQL) 18.4', $version);
    }
}
