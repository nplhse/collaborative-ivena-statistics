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
use App\Allocation\Infrastructure\Factory\IndicationGroupFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Query\Catalog\CatalogCoverageQuery;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * Fixture (projection rebuilt from it, clock in 2025), 37 allocations in total, all in one state and dispatch area:
 *
 * | hospital | department | indication | created at       | allocations |
 * |----------|------------|------------|------------------|-------------|
 * | North    | Cardiology | STEMI      | 2023-03-10 08:00 | 4           |
 * | North    | Cardiology | STEMI      | 2025-03-10 08:00 | 4           |
 * | South    | Cardiology | NSTEMI     | 2025-04-10 08:00 | 4           |
 * | West     | Cardiology | STEMI      | 2025-05-10 08:00 | 4           |
 * | South    | Surgery    | Trauma     | 2024-05-10 08:00 | 9           |
 * | North    | Urology    | Trauma     | 2024-06-10 08:00 | 4           |
 * | South    | Urology    | Trauma     | 2024-06-10 08:00 | 4           |
 * | West     | Urology    | Trauma     | 2024-06-10 08:00 | 4           |
 *
 * Cardiology has 16 of 37 allocations (43.24 %) at 3 hospitals, North the largest with 8 (50 %). Its year 2023 holds
 * 4 allocations of North only and hides its count (#1860); 2025 holds 12 at 3 hospitals. The total of 16 minus 2025
 * would give 2023 away, and 2023 alone fails the rule, so 2025 is hidden as well (#2796): both together are the shown
 * total. Surgery has 9, below the minimum of 10 (#2877). Every allocation has a department, so all 37 minus the shown
 * departments would give Surgery away: Urology (12), the smallest shown department, is hidden as well (#2922).
 * Surgery and Urology together hold 21 at 3 hospitals, South with 13 (62 %), so Cardiology stays.
 */
#[ShareSetUpBeforeClassChanges]
final class CatalogCoverageQueryTest extends DatabaseKernelTestCase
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
        self::assertSame(37, $coverage->totalAllocationCount);
        self::assertEqualsWithDelta(43.24, $coverage->sharePercent(), 0.005);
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

    public function testADimensionHidesAnEntryWhoseCountTheTotalWouldGiveAway(): void
    {
        $coverage = $this->query()->forDimension(CatalogDimensionKey::Department, self::$ids['urology']);

        self::assertTrue($coverage->suppressed);
        self::assertSame(12, $coverage->allocationCount);
        self::assertSame([], $coverage->years);
        self::assertNull($coverage->sharePercent());
    }

    public function testAnIndicationHidesItsCountWhenItsGroupWouldGiveAHiddenMemberAway(): void
    {
        // #2922: the group holds A 18 (6 per hospital), B 15 (5 per hospital) and C 7 (North). C fails, and the group
        // of 40 minus A and B would give it away, so B is hidden as well; B and C (22, North with 12 = 55 %) pass.
        $hospitals = [self::entity(Hospital::class, self::$ids['north']), self::entity(Hospital::class, self::$ids['south']), self::entity(Hospital::class, self::$ids['west'])];
        $cardiology = self::entity(Department::class, self::$ids['cardiology']);
        $state = $hospitals[0]->getState();
        $area = $hospitals[0]->getDispatchArea();
        self::assertNotNull($state);
        self::assertNotNull($area);
        $a = IndicationNormalizedFactory::createOne(['name' => 'Indication A']);
        $b = IndicationNormalizedFactory::createOne(['name' => 'Indication B']);
        $c = IndicationNormalizedFactory::createOne(['name' => 'Indication C']);
        foreach ($hospitals as $hospital) {
            self::allocations($hospital, $cardiology, $a, '2025-01-10 08:00:00', 6, $state, $area);
            self::allocations($hospital, $cardiology, $b, '2025-01-11 08:00:00', 5, $state, $area);
        }
        self::allocations($hospitals[0], $cardiology, $c, '2025-01-12 08:00:00', 7, $state, $area);
        IndicationGroupFactory::createOne(['name' => 'Group ABC', 'indications' => [$a, $b, $c]]);

        self::assertFalse($this->query()->forDimension(CatalogDimensionKey::Indication, (int) $a->getId())->suppressed);
        self::assertTrue($this->query()->forDimension(CatalogDimensionKey::Indication, (int) $b->getId())->suppressed);
        self::assertTrue($this->query()->forDimension(CatalogDimensionKey::Indication, (int) $c->getId())->suppressed);
        self::assertFalse($this->query()->forIndicationIds([(int) $a->getId(), (int) $b->getId(), (int) $c->getId()])->suppressed);
    }

    public function testADispatchAreaHidesItsCountWhenItsStateWouldGiveAHiddenAreaAway(): void
    {
        // #2922: Bavaria holds Munich and Nuremberg (16 each, 6/5/5) and Augsburg (7 at North), Hesse also Offenbach
        // (12, 4 per hospital). Augsburg fails. All allocations minus the shown areas would give it away, so the
        // smallest shown area, Offenbach, is hidden (Augsburg and Offenbach: 19, North with 11 = 58 %). Bavaria minus
        // its shown areas still gives Augsburg away, so Munich, the smallest shown area of Bavaria, is hidden too.
        $hospitals = [self::entity(Hospital::class, self::$ids['north']), self::entity(Hospital::class, self::$ids['south']), self::entity(Hospital::class, self::$ids['west'])];
        $cardiology = self::entity(Department::class, self::$ids['cardiology']);
        $stemi = self::entity(IndicationNormalized::class, self::$ids['stemi']);
        $hesse = $hospitals[0]->getState();
        self::assertNotNull($hesse);
        $bavaria = StateFactory::createOne(['name' => 'Bayern']);
        $munich = DispatchAreaFactory::createOne(['name' => 'München', 'state' => $bavaria]);
        $nuremberg = DispatchAreaFactory::createOne(['name' => 'Nürnberg', 'state' => $bavaria]);
        $augsburg = DispatchAreaFactory::createOne(['name' => 'Augsburg', 'state' => $bavaria]);
        $offenbach = DispatchAreaFactory::createOne(['name' => 'Offenbach', 'state' => $hesse]);
        foreach ($hospitals as $index => $hospital) {
            self::allocations($hospital, $cardiology, $stemi, '2025-01-10 08:00:00', 0 === $index ? 6 : 5, $bavaria, $munich);
            self::allocations($hospital, $cardiology, $stemi, '2025-01-11 08:00:00', 0 === $index ? 6 : 5, $bavaria, $nuremberg);
            self::allocations($hospital, $cardiology, $stemi, '2025-01-12 08:00:00', 4, $hesse, $offenbach);
        }
        self::allocations($hospitals[0], $cardiology, $stemi, '2025-01-13 08:00:00', 7, $bavaria, $augsburg);

        $hidden = array_map(
            fn (DispatchArea $area): bool => $this->query()->forDimension(CatalogDimensionKey::DispatchArea, (int) $area->getId())->suppressed,
            ['munich' => $munich, 'nuremberg' => $nuremberg, 'augsburg' => $augsburg, 'offenbach' => $offenbach],
        );

        self::assertSame(['munich' => true, 'nuremberg' => false, 'augsburg' => true, 'offenbach' => true], $hidden);
    }

    public function testAnIndicationGroupHidesAYearThatTheYearsOfItsMembersWouldGiveAway(): void
    {
        // #2922: X shows 2024 (4 per hospital) and 2025 (6 per hospital). Y hides 2024 (4 at North) and, as its
        // follow-up, 2025 (4 per hospital). The group's 2024 (16) minus X's 12 would give Y's 2024 away, so the group
        // hides 2024. Its 2025 (30) minus X's 18 leaves 12 at 3 hospitals, which passes.
        $hospitals = [self::entity(Hospital::class, self::$ids['north']), self::entity(Hospital::class, self::$ids['south']), self::entity(Hospital::class, self::$ids['west'])];
        $cardiology = self::entity(Department::class, self::$ids['cardiology']);
        $state = $hospitals[0]->getState();
        $area = $hospitals[0]->getDispatchArea();
        self::assertNotNull($state);
        self::assertNotNull($area);
        $x = IndicationNormalizedFactory::createOne(['name' => 'Indication X']);
        $y = IndicationNormalizedFactory::createOne(['name' => 'Indication Y']);
        foreach ($hospitals as $hospital) {
            self::allocations($hospital, $cardiology, $x, '2024-01-10 08:00:00', 4, $state, $area);
            self::allocations($hospital, $cardiology, $x, '2025-01-10 08:00:00', 6, $state, $area);
            self::allocations($hospital, $cardiology, $y, '2025-01-11 08:00:00', 4, $state, $area);
        }
        self::allocations($hospitals[0], $cardiology, $y, '2024-01-11 08:00:00', 4, $state, $area);
        IndicationGroupFactory::createOne(['name' => 'Group XY', 'indications' => [$x, $y]]);

        $coverage = $this->query()->forIndicationIds([(int) $x->getId(), (int) $y->getId()]);

        self::assertFalse($coverage->suppressed);
        self::assertSame([['year' => 2024, 'count' => 16, 'hidden' => true], ['year' => 2025, 'count' => 30, 'hidden' => false]], $coverage->years);
    }

    public function testAStateHidesAYearThatTheYearsOfItsDispatchAreasWouldGiveAway(): void
    {
        // #2922: as for the indication group, with Munich (X) and Augsburg (Y) in Bavaria.
        $hospitals = [self::entity(Hospital::class, self::$ids['north']), self::entity(Hospital::class, self::$ids['south']), self::entity(Hospital::class, self::$ids['west'])];
        $cardiology = self::entity(Department::class, self::$ids['cardiology']);
        $stemi = self::entity(IndicationNormalized::class, self::$ids['stemi']);
        $bavaria = StateFactory::createOne(['name' => 'Bayern']);
        $munich = DispatchAreaFactory::createOne(['name' => 'München', 'state' => $bavaria]);
        $augsburg = DispatchAreaFactory::createOne(['name' => 'Augsburg', 'state' => $bavaria]);
        foreach ($hospitals as $hospital) {
            self::allocations($hospital, $cardiology, $stemi, '2024-01-10 08:00:00', 4, $bavaria, $munich);
            self::allocations($hospital, $cardiology, $stemi, '2025-01-10 08:00:00', 6, $bavaria, $munich);
            self::allocations($hospital, $cardiology, $stemi, '2025-01-11 08:00:00', 4, $bavaria, $augsburg);
        }
        self::allocations($hospitals[0], $cardiology, $stemi, '2024-01-11 08:00:00', 4, $bavaria, $augsburg);

        $coverage = $this->query()->forDimension(CatalogDimensionKey::State, (int) $bavaria->getId());

        self::assertFalse($coverage->suppressed);
        self::assertSame([['year' => 2024, 'count' => 16, 'hidden' => true], ['year' => 2025, 'count' => 30, 'hidden' => false]], $coverage->years);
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
        self::assertEqualsWithDelta(43.24, $coverage->sharePercent(), 0.005);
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
        self::assertSame(12, $coverage->allocationCount);
        self::assertEqualsWithDelta(32.43, $coverage->sharePercent(), 0.005);
        self::assertSame(1, $coverage->hospitalCount);
        self::assertSame([['year' => 2023, 'count' => 4, 'hidden' => false], ['year' => 2024, 'count' => 4, 'hidden' => false], ['year' => 2025, 'count' => 4, 'hidden' => false]], $coverage->years, 'The hospital page shows its own years.');
    }

    public function testAHospitalWithoutViewPermissionShowsOnlyItsYears(): void
    {
        $coverage = $this->query()->forHospital(self::$ids['north'], false);

        self::assertFalse($coverage->revealSensitiveMetrics);
        self::assertSame([0, 0, 0], [$coverage->allocationCount, $coverage->totalAllocationCount, $coverage->hospitalCount]);
        self::assertNull($coverage->sharePercent());
        self::assertSame([['year' => 2023, 'count' => 1, 'hidden' => false], ['year' => 2024, 'count' => 1, 'hidden' => false], ['year' => 2025, 'count' => 1, 'hidden' => false]], $coverage->years, 'years show presence, not volume');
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
        $urology = DepartmentFactory::createOne(['name' => 'Urology']);
        $stemi = IndicationNormalizedFactory::createOne(['name' => 'STEMI']);
        $nstemi = IndicationNormalizedFactory::createOne(['name' => 'NSTEMI']);
        $trauma = IndicationNormalizedFactory::createOne(['name' => 'Trauma']);
        foreach (['north' => $north, 'south' => $south, 'west' => $west, 'cardiology' => $cardiology, 'surgery' => $surgery, 'urology' => $urology, 'stemi' => $stemi, 'nstemi' => $nstemi] as $name => $entity) {
            self::$ids[$name] = (int) $entity->getId();
        }

        self::allocations($north, $cardiology, $stemi, '2023-03-10 08:00:00', 4, $state, $area);
        self::allocations($north, $cardiology, $stemi, '2025-03-10 08:00:00', 4, $state, $area);
        self::allocations($south, $cardiology, $nstemi, '2025-04-10 08:00:00', 4, $state, $area);
        self::allocations($west, $cardiology, $stemi, '2025-05-10 08:00:00', 4, $state, $area);
        self::allocations($south, $surgery, $trauma, '2024-05-10 08:00:00', 9, $state, $area);
        foreach ([$north, $south, $west] as $hospital) {
            self::allocations($hospital, $urology, $trauma, '2024-06-10 08:00:00', 4, $state, $area);
        }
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
