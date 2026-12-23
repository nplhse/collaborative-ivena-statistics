<?php

declare(strict_types=1);

namespace App\Tests\Admin\Integration\Query;

use App\Admin\Infrastructure\Query\DatabaseDiagnosticsQuery;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;

final class DatabaseDiagnosticsQueryTest extends DatabaseKernelTestCase
{
    public function testReadsTheServerSettingsAndClock(): void
    {
        $before = microtime(true);
        $facts = self::getContainer()->get(DatabaseDiagnosticsQuery::class)->serverFacts();
        $after = microtime(true);

        self::assertNotNull($facts);
        self::assertMatchesRegularExpression('/^\d+(\.\d+)?/', $facts['version']);
        self::assertSame('UTF8', $facts['encoding']);
        self::assertNotSame('', $facts['time_zone']);
        // The test database runs on this machine, so its clock matches the one of PHP.
        self::assertEqualsWithDelta(($before + $after) / 2, $facts['epoch'], 5.0);
    }
}
