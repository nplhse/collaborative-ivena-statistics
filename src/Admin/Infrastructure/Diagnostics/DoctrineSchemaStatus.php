<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\Diagnostics;

use Doctrine\Migrations\DependencyFactory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaValidator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Migrations and mapping against the database, for the system diagnostics page (#2666).
 */
final readonly class DoctrineSchemaStatus
{
    public function __construct(
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private DependencyFactory $dependencyFactory,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function pendingMigrations(): int
    {
        return \count($this->dependencyFactory->getMigrationStatusCalculator()->getNewMigrations());
    }

    /**
     * Statements `doctrine:schema:update` would run, as `doctrine:schema:validate` counts them. It compares the
     * whole schema and can take seconds, so the page loads it on its own.
     */
    public function schemaChanges(): int
    {
        return \count(new SchemaValidator($this->entityManager)->getUpdateSchemaList());
    }
}
