<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Infrastructure\Database;

use App\Encounter\Infrastructure\Database\EdVisitTables;
use PHPUnit\Framework\TestCase;

/**
 * That the list is complete without the plugin is tested by SchemaDiffDropsNoTableTest.
 */
final class EdVisitTablesTest extends TestCase
{
    public function testWithThePluginTheTablesStayVisibleForTheSchemaDiff(): void
    {
        $tables = new EdVisitTables(['EdVisitBundle' => self::class]);

        self::assertSame([], $tables->tables());
    }
}
