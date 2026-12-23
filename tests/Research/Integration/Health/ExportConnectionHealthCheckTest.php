<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Health;

use App\Research\Infrastructure\Export\ExportConnection;
use App\Research\Infrastructure\Health\ExportConnectionHealthCheck;
use App\Shared\Application\Health\HealthCheckStatus;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The health check of the export connection (ADR 045) on the connection of the test environment, which shares the
 * writable application user.
 */
#[CoversClass(ExportConnectionHealthCheck::class)]
final class ExportConnectionHealthCheckTest extends DatabaseKernelTestCase
{
    public function testTheTestEnvironmentAcceptsTheWritableApplicationUser(): void
    {
        $check = self::getContainer()->get(ExportConnectionHealthCheck::class);

        $result = $check->check();

        self::assertSame(HealthCheckStatus::Healthy, $result->status, 'app.research.expect_read_only is off in the test environment');
        self::assertSame('writable', $result->value);
    }

    public function testAWritableConnectionIsDegradedWhereReadOnlyIsExpected(): void
    {
        $check = new ExportConnectionHealthCheck(self::getContainer()->get(ExportConnection::class), true);

        $result = $check->check();

        self::assertSame(HealthCheckStatus::Degraded, $result->status);
    }
}
