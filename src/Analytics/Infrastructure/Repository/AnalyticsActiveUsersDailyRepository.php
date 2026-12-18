<?php

declare(strict_types=1);

namespace App\Analytics\Infrastructure\Repository;

use App\Analytics\Domain\Entity\AnalyticsActiveUsersDaily;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AnalyticsActiveUsersDaily>
 */
final class AnalyticsActiveUsersDailyRepository extends ServiceEntityRepository
{
    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AnalyticsActiveUsersDaily::class);
    }

    public function findByDate(\DateTimeImmutable $date): ?AnalyticsActiveUsersDaily
    {
        return $this->findOneBy(['date' => $date]);
    }
}
