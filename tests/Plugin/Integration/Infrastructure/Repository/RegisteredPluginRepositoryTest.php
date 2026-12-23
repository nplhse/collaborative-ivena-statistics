<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Integration\Infrastructure\Repository;

use App\Plugin\Application\PluginKey;
use App\Plugin\Domain\Entity\RegisteredPlugin;
use App\Plugin\Infrastructure\Repository\RegisteredPluginRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The record of plugin keys (ADR 059) and of the data tables of each plugin (#2888), written by `app:plugin:status`.
 */
final class RegisteredPluginRepositoryTest extends DatabaseKernelTestCase
{
    public function testANewKeyIsRecordedWithItsPackageAndDataTables(): void
    {
        $this->record(new PluginKey('acme', 'acme/plugin', null), [['table' => 'acme_visit']]);

        self::assertSame('acme/plugin', $this->plugin()->getPackage());
        self::assertSame([['table' => 'acme_visit']], $this->plugin()->getDataTables());
    }

    public function testARecordedPluginGetsItsCurrentDataTablesAndKeepsItsFirstDate(): void
    {
        $this->record(new PluginKey('acme', 'acme/plugin', null), [['table' => 'acme_old']]);
        $firstSeen = $this->plugin()->getFirstSeenAt();

        $this->record(new PluginKey('acme', 'acme/plugin', 'acme/plugin'), [['table' => 'acme_visit']]);

        self::assertSame([['table' => 'acme_visit']], $this->plugin()->getDataTables());
        self::assertEquals($firstSeen, $this->plugin()->getFirstSeenAt());
    }

    public function testAKeyOfAnotherPackageKeepsItsRecord(): void
    {
        $this->record(new PluginKey('acme', 'acme/plugin', null), [['table' => 'acme_visit']]);

        $this->record(new PluginKey('acme', 'other/plugin', 'acme/plugin'), [['table' => 'other_visit']]);

        self::assertSame('acme/plugin', $this->plugin()->getPackage());
        self::assertSame([['table' => 'acme_visit']], $this->plugin()->getDataTables());
    }

    /**
     * @param list<array<string, mixed>> $dataTables
     */
    private function record(PluginKey $key, array $dataTables): void
    {
        self::getContainer()->get(RegisteredPluginRepository::class)->record([$key], [$key->key => $dataTables]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function plugin(): RegisteredPlugin
    {
        $plugin = self::getContainer()->get(RegisteredPluginRepository::class)->find('acme');
        self::assertInstanceOf(RegisteredPlugin::class, $plugin);

        return $plugin;
    }
}
