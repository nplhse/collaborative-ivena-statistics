<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Infrastructure\Query\Catalog;

use App\Allocation\Application\DTO\CatalogCoverage;
use App\Allocation\Application\Explore\Catalog\CatalogDimensionKey;
use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Domain\Entity\State;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Query\Catalog\CatalogCoverageQuery;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * Fixture (projection rebuilt from it, clock in 2025), 25 allocations in total:
 *
 * | hospital | department | indication | created at       | allocations |
 * |----------|------------|------------|------------------|-------------|
 * | North    | Cardiology | STEMI      | 2023-03-10 08:00 | 4           |
 * | North    | Cardiology | STEMI      | 2025-03-10 08:00 | 4           |
 * | South    | Cardiology | NSTEMI     | 2025-04-10 08:00 | 4           |
 * | West     | Cardiology | STEMI      | 2025-05-10 08:00 | 4           |
 * | South    | Surgery    | Trauma     | 2024-05-10 08:00 | 9           |
 *
 * Cardiology has 16 of 25 allocations (64 %) at 3 hospitals, North the largest with 8 (50 %). Its year 2023 holds
 * 4 allocations of North only and hides its count (#1860); 2025 holds 12 at 3 hospitals. The total of 16 minus 2025
 * would give 2023 away, and 2023 alone fails the rule, so 2025 is hidden as well (#2796): both together are the shown
 * total. Surgery has 9, below the minimum of 10 (#2877).
 */
#[ShareSetUpBeforeClassChanges]
final class CatalogCoverageQueryTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use CreatesDataForTheClass;

    /** @var array<string, int> */
    private static array $ids = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::createDataForTheClass(static function (): void {
            self::seed();
        });
    }

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2025-07-01 12:00:00');
    }

    public function testADimensionCountsItsAllocationsHospitalsAndYears(): void
    {
        $coverage = $this->query()->forDimension(CatalogDimensionKey::Department, self::$ids['cardiology']);

        self::assertFalse($coverage->suppressed);
        self::assertSame(16, $coverage->allocationCount);
        self::assertSame(25, $coverage->totalAllocationCount);
        self::assertSame(64.0, $coverage->sharePercent());
        self::assertSame([3, 1, 1], [$coverage->hospitalCount, $coverage->dispatchAreaCount, $coverage->stateCount]);
        self::assertSame([['year' => 2023, 'count' => 4, 'hidden' => true], ['year' => 2025, 'count' => 12, 'hidden' => true]], $coverage->years);
        self::assertSame('2023-03-10 08:00', $coverage->firstAt?->format('Y-m-d H:i'));
        self::assertSame('2025-05-10 08:00', $coverage->lastAt?->format('Y-m-d H:i'));
        self::assertSame(2025, $coverage->currentYear);
    }

    public function testADimensionBelowTheMinimumKeepsOnlyItsCount(): void
    {
        $coverage = $this->query()->forDimension(CatalogDimensionKey::Department, self::$ids['surgery']);

        self::assertTrue($coverage->suppressed);
        self::assertSame(9, $coverage->allocationCount);
        self::assertSame([0, 0, 0], [$coverage->hospitalCount, $coverage->dispatchAreaCount, $coverage->stateCount]);
        self::assertSame([], $coverage->years);
        self::assertNull($coverage->firstAt);
        self::assertNull($coverage->sharePercent());
    }

    public function testADimensionOfFewHospitalsOrOneDominatingHospitalIsSuppressed(): void
    {
        // #1860: Neurology at North and South only (12 allocations, 2 hospitals); Orthopedics with North 20 of 22
        // (91 % > 85 %) although three hospitals contribute.
        $north = self::entity(Hospital::class, self::$ids['north']);
        $stemi = self::entity(IndicationNormalized::class, self::$ids['stemi']);
        $state = $north->getState();
        $area = $north->getDispatchArea();
        self::assertNotNull($state);
        self::assertNotNull($area);
        $neurology = DepartmentFactory::createOne(['name' => 'Neurology']);
        $orthopedics = DepartmentFactory::createOne(['name' => 'Orthopedics']);
        self::allocations($north, $neurology, $stemi, '2025-02-10 08:00:00', 6, $state, $area);
        self::allocations(self::entity(Hospital::class, self::$ids['south']), $neurology, $stemi, '2025-02-11 08:00:00', 6, $state, $area);
        self::allocations($north, $orthopedics, $stemi, '2025-02-12 08:00:00', 20, $state, $area);
        self::allocations(self::entity(Hospital::class, self::$ids['south']), $orthopedics, $stemi, '2025-02-13 08:00:00', 1, $state, $area);
        self::allocations(self::entity(Hospital::class, self::$ids['west']), $orthopedics, $stemi, '2025-02-14 08:00:00', 1, $state, $area);

        self::assertTrue($this->query()->forDimension(CatalogDimensionKey::Department, (int) $neurology->getId())->suppressed);
        self::assertTrue($this->query()->forDimension(CatalogDimensionKey::Department, (int) $orthopedics->getId())->suppressed);
    }

    public function testADimensionWithoutAllocationsHasNoData(): void
    {
        $unused = DepartmentFactory::createOne(['name' => 'Unused']);

        $coverage = $this->query()->forDimension(CatalogDimensionKey::Department, (int) $unused->getId());

        self::assertFalse($coverage->hasData());
    }

    public function testIndicationsAreCountedTogether(): void
    {
        $coverage = $this->query()->forIndicationIds([self::$ids['stemi'], self::$ids['nstemi']]);

        self::assertSame(16, $coverage->allocationCount);
        self::assertSame(64.0, $coverage->sharePercent());
        self::assertSame(3, $coverage->hospitalCount);
        self::assertSame([['year' => 2023, 'count' => 4, 'hidden' => true], ['year' => 2025, 'count' => 12, 'hidden' => true]], $coverage->years);
    }

    public function testNoIndicationsMeanNoData(): void
    {
        $coverage = $this->query()->forIndicationIds([]);

        self::assertFalse($coverage->hasData());
    }

    public function testAHospitalWithViewPermissionShowsItsVolume(): void
    {
        $coverage = $this->query()->forHospital(self::$ids['north'], true);

        self::assertTrue($coverage->revealSensitiveMetrics);
        self::assertSame(8, $coverage->allocationCount);
        self::assertSame(32.0, $coverage->sharePercent());
        self::assertSame(1, $coverage->hospitalCount);
        self::assertSame([['year' => 2023, 'count' => 4, 'hidden' => false], ['year' => 2025, 'count' => 4, 'hidden' => false]], $coverage->years, 'The hospital page shows its own years.');
    }

    public function testAHospitalWithoutViewPermissionShowsOnlyItsYears(): void
    {
        $coverage = $this->query()->forHospital(self::$ids['north'], false);

        self::assertFalse($coverage->revealSensitiveMetrics);
        self::assertSame([0, 0, 0], [$coverage->allocationCount, $coverage->totalAllocationCount, $coverage->hospitalCount]);
        self::assertNull($coverage->sharePercent());
        self::assertSame([['year' => 2023, 'count' => 1, 'hidden' => false], ['year' => 2025, 'count' => 1, 'hidden' => false]], $coverage->years, 'years show presence, not volume');
        // #2823: the exact data period would show when the hospital imported.
        self::assertNull($coverage->firstAt);
        self::assertNull($coverage->lastAt);
        self::assertTrue($coverage->hasData());
    }

    public function testAHospitalWithoutAllocationsHasNoData(): void
    {
        $empty = HospitalFactory::createOne(['name' => 'Empty', 'owner' => null]);

        $coverage = $this->query()->forHospital((int) $empty->getId(), true);

        self::assertFalse($coverage->hasData());
        self::assertEquals(CatalogCoverage::empty(), $coverage);
    }

    private static function seed(): void
    {
        $state = StateFactory::createOne(['name' => 'Hessen']);
        $area = DispatchAreaFactory::createOne(['name' => 'Frankfurt', 'state' => $state]);
        AssignmentFactory::createOne(['name' => 'Rettungsdienst']);
        SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        IndicationRawFactory::createOne(['name' => 'Brustschmerz']);
        $north = HospitalFactory::createOne(['name' => 'North', 'owner' => null, 'state' => $state, 'dispatchArea' => $area]);
        $south = HospitalFactory::createOne(['name' => 'South', 'owner' => null, 'state' => $state, 'dispatchArea' => $area]);
        $west = HospitalFactory::createOne(['name' => 'West', 'owner' => null, 'state' => $state, 'dispatchArea' => $area]);
        $cardiology = DepartmentFactory::createOne(['name' => 'Cardiology']);
        $surgery = DepartmentFactory::createOne(['name' => 'Surgery']);
        $stemi = IndicationNormalizedFactory::createOne(['name' => 'STEMI']);
        $nstemi = IndicationNormalizedFactory::createOne(['name' => 'NSTEMI']);
        $trauma = IndicationNormalizedFactory::createOne(['name' => 'Trauma']);
        foreach (['north' => $north, 'south' => $south, 'west' => $west, 'cardiology' => $cardiology, 'surgery' => $surgery, 'stemi' => $stemi, 'nstemi' => $nstemi] as $name => $entity) {
            self::$ids[$name] = (int) $entity->getId();
        }

        self::allocations($north, $cardiology, $stemi, '2023-03-10 08:00:00', 4, $state, $area);
        self::allocations($north, $cardiology, $stemi, '2025-03-10 08:00:00', 4, $state, $area);
        self::allocations($south, $cardiology, $nstemi, '2025-04-10 08:00:00', 4, $state, $area);
        self::allocations($west, $cardiology, $stemi, '2025-05-10 08:00:00', 4, $state, $area);
        self::allocations($south, $surgery, $trauma, '2024-05-10 08:00:00', 9, $state, $area);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function entity(string $class, int $id): object
    {
        $entity = self::getContainer()->get(EntityManagerInterface::class)->find($class, $id);
        self::assertInstanceOf($class, $entity);

        return $entity;
    }

    private static function allocations(Hospital $hospital, Department $department, IndicationNormalized $indication, string $createdAt, int $count, State $state, DispatchArea $area): void
    {
        $import = ImportFactory::createOne(['hospital' => $hospital, 'name' => $hospital->getName().' '.$createdAt]);
        flush_after(static function () use ($hospital, $department, $indication, $createdAt, $count, $state, $area, $import): void {
            AllocationFactory::createMany($count, [
                'hospital' => $hospital,
                'import' => $import,
                'state' => $state,
                'dispatchArea' => $area,
                'department' => $department,
                'indicationNormalized' => $indication,
                'createdAt' => new \DateTimeImmutable($createdAt),
                'arrivalAt' => new \DateTimeImmutable($createdAt)->modify('+20 minutes'),
            ]);
        });

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport((int) $import->getId());
    }

    private function query(): CatalogCoverageQuery
    {
        return self::getContainer()->get(CatalogCoverageQuery::class);
    }
}
