<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\MciCaseFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\DependencyFactory;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * #3413: "I-" (not infectious) was stored like an infection.
 */
#[ResetDatabase]
final class NotInfectiousMigrationTest extends KernelTestCase
{
    private const string MIGRATION = 'DoctrineMigrations\\Version20261227222922';

    #[TestWith(['allocation'])]
    #[TestWith(['mci_case'])]
    #[TestWith(['allocation_stats_projection'])]
    public function testRemovesOnlyTheInfectionThatMeansNotInfectious(string $table): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $this->seed();
        self::assertSame(['I+', 'I-'], $this->infectionNames($connection, $table));

        $dependencyFactory = self::getContainer()->get('doctrine.migrations.dependency_factory');
        self::assertInstanceOf(DependencyFactory::class, $dependencyFactory);
        self::assertTrue($dependencyFactory->getMigrationRepository()->hasMigration(self::MIGRATION));
        $migration = $dependencyFactory->getMigrationFactory()->createVersion(self::MIGRATION);
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }

        self::assertSame(['I+', null], $this->infectionNames($connection, $table));
    }

    private function seed(): void
    {
        UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $dispatchArea]);
        $import = ImportFactory::createOne(['hospital' => $hospital]);
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        IndicationRawFactory::createOne();

        foreach (['I+', 'I-'] as $name) {
            $infection = InfectionFactory::createOne(['name' => $name]);
            $attributes = ['import' => $import, 'hospital' => $hospital, 'state' => $state, 'dispatchArea' => $dispatchArea, 'infection' => $infection];
            AllocationFactory::createOne([...$attributes, 'occasion' => null, 'secondaryTransport' => null, 'indicationNormalized' => null, 'secondaryIndicationNormalized' => null, 'assessment' => null]);
            MciCaseFactory::createOne([...$attributes, 'occasion' => null, 'indicationNormalized' => null]);
        }

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport((int) $import->getId());
    }

    /**
     * @return list<string|null>
     */
    private function infectionNames(Connection $connection, string $table): array
    {
        return $connection->fetchFirstColumn(sprintf('SELECT i.name FROM %s t LEFT JOIN infection i ON i.id = t.infection_id ORDER BY t.id', $table));
    }
}
