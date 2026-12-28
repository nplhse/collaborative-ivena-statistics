<?php

declare(strict_types=1);

namespace App\Demo\Application;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

final readonly class Service
{
    public function __construct(private EntityManagerInterface $em, private ManagerRegistry $registry, private Connection $connection)
    {
    }

    public function run(): void
    {
        $this->em->getRepository(\stdClass::class);
        $this->registry->getRepository(\stdClass::class);
        $this->em->find(\stdClass::class, 1);
        $this->connection->fetchOne('SELECT 1');
        $this->connection->executeQuery('SELECT 1');
        $this->connection->executeStatement('DELETE FROM demo');
        $this->em->persist(new \stdClass());
        $this->em->flush();
    }
}

namespace App\Demo\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;

final readonly class Query
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function run(): void
    {
        $this->em->getRepository(\stdClass::class);
    }
}

namespace App\Tests\Demo\Application;

use Doctrine\ORM\EntityManagerInterface;

final readonly class ServiceTest
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function run(): void
    {
        $this->em->find(\stdClass::class, 1);
    }
}
