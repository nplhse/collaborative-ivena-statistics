<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Integration\Infrastructure\Health;

use App\Plugin\Infrastructure\Health\RemovedPluginHealthCheck;
use App\Shared\Application\Health\HealthCheckStatus;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;

final class RemovedPluginHealthCheckTest extends DatabaseKernelTestCase
{
    public function testInstalledPluginsAreHealthy(): void
    {
        $result = self::getContainer()->get(RemovedPluginHealthCheck::class)->check();

        self::assertSame(HealthCheckStatus::Healthy, $result->status);
        self::assertSame('ok', $result->value);
        self::assertFalse($result->public);
    }

    public function testExecutedMigrationsOfARemovedPluginMakeHealthDegraded(): void
    {
        self::getContainer()->get(Connection::class)->insert('doctrine_migration_versions', [
            'version' => 'Cois\Plugin\Gone\Migrations\Version20261201000000',
            'executed_at' => '2026-12-01 10:00:00',
            'execution_time' => 1,
        ]);

        $result = self::getContainer()->get(RemovedPluginHealthCheck::class)->check();

        self::assertSame(HealthCheckStatus::Degraded, $result->status);
        self::assertSame('removed, data not purged: Cois\Plugin\Gone\Migrations', $result->value);
    }
}
