<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Integration\Infrastructure;

use App\Shared\Application\Plugin\RemovedPluginsInterface;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;

final class RemovedPluginsTest extends DatabaseKernelTestCase
{
    public function testInstalledPluginsAreNotRemoved(): void
    {
        self::assertSame([], self::getContainer()->get(RemovedPluginsInterface::class)->namespaces());
    }

    public function testExecutedMigrationsOfANamespaceWithoutPathBelongToARemovedPlugin(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        foreach (['Cois\Plugin\Gone\Migrations\Version20261201000000', 'Cois\Plugin\Gone\Migrations\Version20261202000000', 'Cois\Plugin\Away\Migrations\Version20261201000000'] as $version) {
            $connection->insert('doctrine_migration_versions', ['version' => $version, 'executed_at' => '2026-12-01 10:00:00', 'execution_time' => 1]);
        }

        self::assertSame(['Cois\Plugin\Away\Migrations', 'Cois\Plugin\Gone\Migrations'], self::getContainer()->get(RemovedPluginsInterface::class)->namespaces());
    }
}
