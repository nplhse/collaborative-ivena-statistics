<?php

declare(strict_types=1);

namespace App\Plugin\Infrastructure\Repository;

use App\Plugin\Application\PluginKey;
use App\Plugin\Domain\Entity\RegisteredPluginKey;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RegisteredPluginKey>
 */
final class RegisteredPluginKeyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RegisteredPluginKey::class);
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
     * Records the keys that are not recorded yet. A recorded key keeps its package, also when another package declares
     * it now; PluginStatus reports that as a problem.
     *
     * @param list<PluginKey> $keys
     */
    public function recordNew(array $keys): void
    {
        $recorded = false;
        foreach ($keys as $key) {
            if (null === $key->recordedPackage) {
                $this->getEntityManager()->persist(new RegisteredPluginKey($key->key, $key->package));
                $recorded = true;
            }
        }

        if ($recorded) {
            $this->getEntityManager()->flush();
        }
    }
}
