<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Export;

use App\Allocation\Application\Export\AllocationListFilterApplicator;
use App\Allocation\Application\Export\DTO\AllocationListFilterCriteria;
use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SecondaryTransportFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Fixture, one allocation per row:
 *
 * | allocation | secondary transport | occasion | secondary indication | infection | created at       |
 * |------------|---------------------|----------|----------------------|-----------|------------------|
 * | A          | Helicopter          | Fall     | –                    | –         | 2026-02-28 23:59 |
 * | B          | Ambulance           | –        | Sepsis               | –         | 2026-03-01 00:00 |
 * | C          | –                   | Fall     | –                    | Covid     | 2026-03-31 23:59 |
 * | D          | –                   | –        | –                    | –         | 2026-04-01 00:00 |
 */
#[ResetDatabase]
final class AllocationListFilterApplicatorTest extends KernelTestCase
{
    use Factories;

    /** @var array<string, int> */
    private array $ids = [];

    /** @var array<string, int> */
    private array $references = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->seed();
    }

    /**
     * @param \Closure(array<string, int>): AllocationListFilterCriteria $criteria
     * @param list<string>                                               $expected
     */
    #[DataProvider('criteriaProvider')]
    public function testKeepsTheMatchingAllocations(\Closure $criteria, array $expected): void
    {
        $qb = self::getContainer()->get(EntityManagerInterface::class)->createQueryBuilder()
            ->select('a.id')
            ->from(Allocation::class, 'a')
            ->leftJoin('a.secondaryTransport', 'st')
            ->orderBy('a.id');

        new AllocationListFilterApplicator()->apply($qb, $criteria($this->references));

        /** @var list<int> $ids */
        $ids = $qb->getQuery()->getSingleColumnResult();
        self::assertSame($expected, array_map(fn (int $id): string => (string) array_search($id, $this->ids, true), $ids));
    }

    /**
     * @return array<string, array{criteria: \Closure(array<string, int>): AllocationListFilterCriteria, expected: list<string>}>
     */
    public static function criteriaProvider(): array
    {
        return [
            'no criteria' => ['criteria' => static fn (array $ref): AllocationListFilterCriteria => new AllocationListFilterCriteria(), 'expected' => ['A', 'B', 'C', 'D']],
            'without secondary transport' => ['criteria' => static fn (array $ref): AllocationListFilterCriteria => new AllocationListFilterCriteria(secondaryTransport: 'none'), 'expected' => ['C', 'D']],
            'with any secondary transport' => ['criteria' => static fn (array $ref): AllocationListFilterCriteria => new AllocationListFilterCriteria(secondaryTransport: 'any'), 'expected' => ['A', 'B']],
            'with one secondary transport' => ['criteria' => static fn (array $ref): AllocationListFilterCriteria => new AllocationListFilterCriteria(secondaryTransport: (string) $ref['Helicopter']), 'expected' => ['A']],
            'without occasion' => ['criteria' => static fn (array $ref): AllocationListFilterCriteria => new AllocationListFilterCriteria(occasion: 'none'), 'expected' => ['B', 'D']],
            'any occasion is no filter' => ['criteria' => static fn (array $ref): AllocationListFilterCriteria => new AllocationListFilterCriteria(occasion: 'any'), 'expected' => ['A', 'B', 'C', 'D']],
            'with one occasion' => ['criteria' => static fn (array $ref): AllocationListFilterCriteria => new AllocationListFilterCriteria(occasion: (string) $ref['Fall']), 'expected' => ['A', 'C']],
            'without secondary indication' => ['criteria' => static fn (array $ref): AllocationListFilterCriteria => new AllocationListFilterCriteria(secondaryIndication: 'none'), 'expected' => ['A', 'C', 'D']],
            'any secondary indication is no filter' => ['criteria' => static fn (array $ref): AllocationListFilterCriteria => new AllocationListFilterCriteria(secondaryIndication: 'any'), 'expected' => ['A', 'B', 'C', 'D']],
            'with one secondary indication' => ['criteria' => static fn (array $ref): AllocationListFilterCriteria => new AllocationListFilterCriteria(secondaryIndication: (string) $ref['Sepsis']), 'expected' => ['B']],
            'not infectious' => ['criteria' => static fn (array $ref): AllocationListFilterCriteria => new AllocationListFilterCriteria(isInfectious: 0), 'expected' => ['A', 'B', 'D']],
            'infectious' => ['criteria' => static fn (array $ref): AllocationListFilterCriteria => new AllocationListFilterCriteria(isInfectious: 1), 'expected' => ['C']],
            'created in March' => ['criteria' => static fn (array $ref): AllocationListFilterCriteria => new AllocationListFilterCriteria(createdFrom: new \DateTimeImmutable('2026-03-01 00:00:00'), createdToExclusive: new \DateTimeImmutable('2026-04-01 00:00:00')), 'expected' => ['B', 'C']],
        ];
    }

    private function seed(): void
    {
        $state = StateFactory::createOne(['name' => 'Hessen']);
        $area = DispatchAreaFactory::createOne(['name' => 'Frankfurt', 'state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'North', 'owner' => null, 'state' => $state, 'dispatchArea' => $area]);
        $import = ImportFactory::createOne(['hospital' => $hospital]);
        AssignmentFactory::createOne(['name' => 'Rettungsdienst']);
        DepartmentFactory::createOne(['name' => 'Innere']);
        SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        IndicationRawFactory::createOne(['name' => 'Brustschmerz']);

        $helicopter = SecondaryTransportFactory::createOne(['name' => 'Helicopter']);
        $ambulance = SecondaryTransportFactory::createOne(['name' => 'Ambulance']);
        $fall = OccasionFactory::createOne(['name' => 'Fall']);
        $sepsis = IndicationNormalizedFactory::createOne(['name' => 'Sepsis']);
        $covid = InfectionFactory::createOne(['name' => 'Covid']);
        $this->references = ['Helicopter' => (int) $helicopter->getId(), 'Fall' => (int) $fall->getId(), 'Sepsis' => (int) $sepsis->getId()];

        $base = ['hospital' => $hospital, 'import' => $import, 'state' => $state, 'dispatchArea' => $area, 'infection' => null, 'secondaryTransport' => null, 'occasion' => null];
        foreach ([
            'A' => ['secondaryTransport' => $helicopter, 'occasion' => $fall, 'createdAt' => new \DateTimeImmutable('2026-02-28 23:59:00')],
            'B' => ['secondaryTransport' => $ambulance, 'secondaryIndicationNormalized' => $sepsis, 'createdAt' => new \DateTimeImmutable('2026-03-01 00:00:00')],
            'C' => ['occasion' => $fall, 'infection' => $covid, 'createdAt' => new \DateTimeImmutable('2026-03-31 23:59:00')],
            'D' => ['createdAt' => new \DateTimeImmutable('2026-04-01 00:00:00')],
        ] as $label => $attributes) {
            $this->ids[$label] = (int) AllocationFactory::createOne([...$base, ...$attributes])->getId();
        }
    }
}
