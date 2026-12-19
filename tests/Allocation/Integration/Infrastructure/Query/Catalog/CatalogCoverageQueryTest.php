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
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * Fixture (projection rebuilt from it, clock in 2025), 12 allocations in total:
 *
 * | hospital | department | indication | created at       | allocations |
 * |----------|------------|------------|------------------|-------------|
 * | North    | Cardiology | STEMI      | 2023-03-10 08:00 | 2           |
 * | North    | Cardiology | STEMI      | 2025-03-10 08:00 | 2           |
 * | South    | Cardiology | NSTEMI     | 2025-04-10 08:00 | 2           |
 * | West     | Cardiology | STEMI      | 2025-05-10 08:00 | 2           |
 * | South    | Surgery    | Trauma     | 2024-05-10 08:00 | 4           |
 *
 * Cardiology has 8 of 12 allocations (66.67 %) at 3 hospitals, North the largest with 4 (50 %). Its year 2023 holds
 * 2 allocations of North only and hides its count (#1860); 2025 holds 6 at 3 hospitals. The total of 8 minus 2025 would
 * give 2023 away, and 2023 alone fails the rule, so 2025 is hidden as well (#2796): both together are the shown total.
 * Surgery has 4, below the minimum of 5.
 */
#[ResetDatabase]
final class CatalogCoverageQueryTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private Hospital $north;
    private Hospital $south;
    private Hospital $west;
    private Department $cardiology;
    private Department $surgery;
    private IndicationNormalized $stemi;
    private IndicationNormalized $nstemi;

    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2025-07-01 12:00:00');
        $this->seed();
    }

    public function testADimensionCountsItsAllocationsHospitalsAndYears(): void
    {
        $coverage = $this->query()->forDimension(CatalogDimensionKey::Department, (int) $this->cardiology->getId());

        self::assertFalse($coverage->suppressed);
        self::assertSame(8, $coverage->allocationCount);
        self::assertSame(12, $coverage->totalAllocationCount);
        self::assertSame(66.67, $coverage->sharePercent());
        self::assertSame([3, 1, 1], [$coverage->hospitalCount, $coverage->dispatchAreaCount, $coverage->stateCount]);
        self::assertSame([['year' => 2023, 'count' => 2, 'hidden' => true], ['year' => 2025, 'count' => 6, 'hidden' => true]], $coverage->years);
        self::assertSame('2023-03-10 08:00', $coverage->firstAt?->format('Y-m-d H:i'));
        self::assertSame('2025-05-10 08:00', $coverage->lastAt?->format('Y-m-d H:i'));
        self::assertSame(2025, $coverage->currentYear);
    }

    public function testADimensionBelowTheMinimumKeepsOnlyItsCount(): void
    {
        $coverage = $this->query()->forDimension(CatalogDimensionKey::Department, (int) $this->surgery->getId());

        self::assertTrue($coverage->suppressed);
        self::assertSame(4, $coverage->allocationCount);
        self::assertSame([0, 0, 0], [$coverage->hospitalCount, $coverage->dispatchAreaCount, $coverage->stateCount]);
        self::assertSame([], $coverage->years);
        self::assertNull($coverage->firstAt);
        self::assertNull($coverage->sharePercent());
    }

    public function testADimensionOfFewHospitalsOrOneDominatingHospitalIsSuppressed(): void
    {
        // #1860: Neurology at North and South only (6 allocations, 2 hospitals); Orthopedics with North 20 of 22
        // (91 % > 85 %) although three hospitals contribute.
        $state = $this->north->getState();
        $area = $this->north->getDispatchArea();
        self::assertNotNull($state);
        self::assertNotNull($area);
        $neurology = DepartmentFactory::createOne(['name' => 'Neurology']);
        $orthopedics = DepartmentFactory::createOne(['name' => 'Orthopedics']);
        $this->allocations($this->north, $neurology, $this->stemi, '2025-02-10 08:00:00', 3, $state, $area);
        $this->allocations($this->south, $neurology, $this->stemi, '2025-02-11 08:00:00', 3, $state, $area);
        $this->allocations($this->north, $orthopedics, $this->stemi, '2025-02-12 08:00:00', 20, $state, $area);
        $this->allocations($this->south, $orthopedics, $this->stemi, '2025-02-13 08:00:00', 1, $state, $area);
        $this->allocations($this->west, $orthopedics, $this->stemi, '2025-02-14 08:00:00', 1, $state, $area);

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
        $coverage = $this->query()->forIndicationIds([(int) $this->stemi->getId(), (int) $this->nstemi->getId()]);

        self::assertSame(8, $coverage->allocationCount);
        self::assertSame(66.67, $coverage->sharePercent());
        self::assertSame(3, $coverage->hospitalCount);
        self::assertSame([['year' => 2023, 'count' => 2, 'hidden' => true], ['year' => 2025, 'count' => 6, 'hidden' => true]], $coverage->years);
    }

    public function testNoIndicationsMeanNoData(): void
    {
        $coverage = $this->query()->forIndicationIds([]);

        self::assertFalse($coverage->hasData());
    }

    public function testAHospitalWithViewPermissionShowsItsVolume(): void
    {
        $coverage = $this->query()->forHospital((int) $this->north->getId(), true);

        self::assertTrue($coverage->revealSensitiveMetrics);
        self::assertSame(4, $coverage->allocationCount);
        self::assertSame(33.33, $coverage->sharePercent());
        self::assertSame(1, $coverage->hospitalCount);
        self::assertSame([['year' => 2023, 'count' => 2, 'hidden' => false], ['year' => 2025, 'count' => 2, 'hidden' => false]], $coverage->years, 'The hospital page shows its own years.');
    }

    public function testAHospitalWithoutViewPermissionShowsOnlyItsYearsAndPeriod(): void
    {
        $coverage = $this->query()->forHospital((int) $this->north->getId(), false);

        self::assertFalse($coverage->revealSensitiveMetrics);
        self::assertSame([0, 0, 0], [$coverage->allocationCount, $coverage->totalAllocationCount, $coverage->hospitalCount]);
        self::assertNull($coverage->sharePercent());
        self::assertSame([['year' => 2023, 'count' => 1, 'hidden' => false], ['year' => 2025, 'count' => 1, 'hidden' => false]], $coverage->years, 'years show presence, not volume');
        self::assertSame('2023-03-10 08:00', $coverage->firstAt?->format('Y-m-d H:i'));
        self::assertSame('2025-03-10 08:00', $coverage->lastAt?->format('Y-m-d H:i'));
    }

    public function testAHospitalWithoutAllocationsHasNoData(): void
    {
        $empty = HospitalFactory::createOne(['name' => 'Empty', 'owner' => null]);

        $coverage = $this->query()->forHospital((int) $empty->getId(), true);

        self::assertFalse($coverage->hasData());
        self::assertEquals(CatalogCoverage::empty(), $coverage);
    }

    private function seed(): void
    {
        $state = StateFactory::createOne(['name' => 'Hessen']);
        $area = DispatchAreaFactory::createOne(['name' => 'Frankfurt', 'state' => $state]);
        AssignmentFactory::createOne(['name' => 'Rettungsdienst']);
        SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        IndicationRawFactory::createOne(['name' => 'Brustschmerz']);
        $this->north = HospitalFactory::createOne(['name' => 'North', 'owner' => null, 'state' => $state, 'dispatchArea' => $area]);
        $this->south = HospitalFactory::createOne(['name' => 'South', 'owner' => null, 'state' => $state, 'dispatchArea' => $area]);
        $this->west = HospitalFactory::createOne(['name' => 'West', 'owner' => null, 'state' => $state, 'dispatchArea' => $area]);
        $this->cardiology = DepartmentFactory::createOne(['name' => 'Cardiology']);
        $this->surgery = DepartmentFactory::createOne(['name' => 'Surgery']);
        $this->stemi = IndicationNormalizedFactory::createOne(['name' => 'STEMI']);
        $this->nstemi = IndicationNormalizedFactory::createOne(['name' => 'NSTEMI']);
        $trauma = IndicationNormalizedFactory::createOne(['name' => 'Trauma']);

        $this->allocations($this->north, $this->cardiology, $this->stemi, '2023-03-10 08:00:00', 2, $state, $area);
        $this->allocations($this->north, $this->cardiology, $this->stemi, '2025-03-10 08:00:00', 2, $state, $area);
        $this->allocations($this->south, $this->cardiology, $this->nstemi, '2025-04-10 08:00:00', 2, $state, $area);
        $this->allocations($this->west, $this->cardiology, $this->stemi, '2025-05-10 08:00:00', 2, $state, $area);
        $this->allocations($this->south, $this->surgery, $trauma, '2024-05-10 08:00:00', 4, $state, $area);
    }

    private function allocations(Hospital $hospital, Department $department, IndicationNormalized $indication, string $createdAt, int $count, State $state, DispatchArea $area): void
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
