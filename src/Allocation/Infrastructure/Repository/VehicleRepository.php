<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Repository;

use App\Allocation\Application\Contracts\VehicleLookupInterface;
use App\Allocation\Domain\Entity\Vehicle;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * @extends ServiceEntityRepository<Vehicle>
 */
#[AsAlias(VehicleLookupInterface::class)]
final class VehicleRepository extends ServiceEntityRepository implements VehicleLookupInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Vehicle::class);
    }

    #[\Override]
    public function findById(int $id): ?Vehicle
    {
        return $this->find($id);
    }

    #[\Override]
    public function findByIds(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        /* @var list<Vehicle> */
        return $this->findBy(['id' => $ids]);
    }

    #[\Override]
    public function findAliasesOf(Vehicle $vehicle): array
    {
        /* @var list<Vehicle> */
        return $this->findBy(['aliasOf' => $vehicle]);
    }
}
