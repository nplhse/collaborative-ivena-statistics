<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure\Repository;

use App\Plugin\Application\PluginKey;
use App\Plugin\Domain\Entity\RegisteredPlugin;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RegisteredPlugin>
 */
final class RegisteredPluginRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RegisteredPlugin::class);
    }

    /**
     * @return array<string, string> package by plugin key
     */
    public function packagesByKey(): array
    {
        $packages = [];
        foreach ($this->findAll() as $registered) {
            $packages[$registered->getKey()] = $registered->getPackage();
        }

        return $packages;
    }

    /**
     * @return array<string, list<array<string, mixed>>> the stored data tables by plugin key (#2888)
     */
    public function dataTablesByKey(): array
    {
        $tables = [];
        foreach ($this->findAll() as $registered) {
            $tables[$registered->getKey()] = $registered->getDataTables();
        }

        return $tables;
    }

    /**
     * Records the keys that are not recorded yet, and the current data table list of each plugin (#2888). A recorded key
     * keeps its package, also when another package declares it now; PluginStatus reports that as a problem, and the row
     * keeps its data table list. The row of a removed plugin is not touched.
     *
     * @param list<PluginKey>                           $keys       the keys of the registered plugin bundles
     * @param array<string, list<array<string, mixed>>> $dataTables normalized data tables by plugin key
     */
    public function record(array $keys, array $dataTables): void
    {
        $changed = false;
        foreach ($keys as $key) {
            if ($key->isTakenByAnotherPackage()) {
                continue;
            }

            $plugin = $this->find($key->key);
            if (!$plugin instanceof RegisteredPlugin) {
                $plugin = new RegisteredPlugin($key->key, $key->package);
                $this->getEntityManager()->persist($plugin);
                $changed = true;
            }

            $changed = $plugin->recordDataTables($dataTables[$key->key] ?? []) || $changed;
        }

        if ($changed) {
            $this->getEntityManager()->flush();
        }
    }
}
