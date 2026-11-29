<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Repository;

use App\Allocation\Domain\Entity\Assignment;
use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\IndicationGroup;
use App\Allocation\Domain\Entity\Infection;
use App\Allocation\Domain\Entity\Occasion;
use App\Allocation\Domain\Entity\SecondaryTransport;
use App\Allocation\Domain\Entity\Speciality;
use App\Allocation\Domain\Entity\State;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Covers the `name` sort of the catalog list queries and the fallback to it for an unknown sort key (#1348);
 * the list pages only render the result.
 *
 * The rows are created as Bravo, Alpha, Charlie, so the order by name differs from the order by id.
 */
#[ResetDatabase]
final class CatalogListNameSortTest extends KernelTestCase
{
    use Factories;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
    }

    /**
     * @param \Closure(array<string, mixed>): void                        $create
     * @param \Closure(ContainerInterface, string, string=): QueryBuilder $listQuery
     */
    #[DataProviderExternal(CatalogListLastChangeSortTest::class, 'catalogs')]
    public function testSortsByNameAscending(\Closure $create, \Closure $listQuery): void
    {
        $this->createRows($create);

        self::assertSame(['Alpha', 'Bravo', 'Charlie'], $this->names($listQuery(self::getContainer(), 'asc', 'name')));
    }

    /**
     * @param \Closure(array<string, mixed>): void                        $create
     * @param \Closure(ContainerInterface, string, string=): QueryBuilder $listQuery
     */
    #[DataProviderExternal(CatalogListLastChangeSortTest::class, 'catalogs')]
    public function testSortsByNameDescending(\Closure $create, \Closure $listQuery): void
    {
        $this->createRows($create);

        self::assertSame(['Charlie', 'Bravo', 'Alpha'], $this->names($listQuery(self::getContainer(), 'desc', 'name')));
    }

    /**
     * @param \Closure(array<string, mixed>): void                        $create
     * @param \Closure(ContainerInterface, string, string=): QueryBuilder $listQuery
     */
    #[DataProviderExternal(CatalogListLastChangeSortTest::class, 'catalogs')]
    public function testAnUnknownSortKeyFallsBackToTheName(\Closure $create, \Closure $listQuery): void
    {
        $this->createRows($create);

        self::assertSame(['Charlie', 'Bravo', 'Alpha'], $this->names($listQuery(self::getContainer(), 'desc', 'unknown')));
    }

    /**
     * @param \Closure(array<string, mixed>): void $create
     */
    private function createRows(\Closure $create): void
    {
        $user = UserFactory::createOne(['username' => 'catalog-sort-user']);
        $create(['name' => 'Bravo', 'createdBy' => $user]);
        $create(['name' => 'Alpha', 'createdBy' => $user]);
        $create(['name' => 'Charlie', 'createdBy' => $user]);
    }

    /**
     * @return list<string|null>
     */
    private function names(QueryBuilder $queryBuilder): array
    {
        /** @var list<Assignment|Department|DispatchArea|IndicationGroup|Infection|Occasion|SecondaryTransport|Speciality|State> $rows */
        $rows = $queryBuilder->getQuery()->getResult();

        return array_map(static fn (object $row): ?string => $row->getName(), $rows);
    }
}
