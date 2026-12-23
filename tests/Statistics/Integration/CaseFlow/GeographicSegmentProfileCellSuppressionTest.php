<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\CaseFlow;

use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\State;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowCriteria;
use App\Statistics\CaseFlow\Application\DTO\CaseFlowMode;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegment;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentCatalog;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentDistributionGroup;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentDistributionRow;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentProfileDimension;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentProfileService;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentProfileView;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowCasesPerHospitalQuery;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowDispatchAreaMatch;
use App\Statistics\CaseFlow\Infrastructure\Query\GeographicSegmentDistributionQuery;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\ORM\EntityManagerInterface;

/**
 * #2516: the small-cell rule on the cells of the Case Flow segment profile.
 *
 * Fixture (public scope, every case from origin area O, all hospitals foreign to the viewer unless stated):
 *
 * | Hospital | emergency, male | inpatient, female | outpatient, female |
 * |----------|-----------------|-------------------|--------------------|
 * | H1       | 10 (resus, CPR) | –                 | 4                  |
 * | H2       | 10              | –                 | 4                  |
 * | H3       | 5               | 6                 | 4                  |
 *
 * Total 43: emergency 25 (3 hospitals), inpatient 6 (H3 only), outpatient 12 (3 hospitals); male 25, female 18
 * (both 3 hospitals); resus and CPR 10 (H1 only). Inpatients are 12 years old (age group 0–17, H3 only), all
 * others 40 (40–49, 3 hospitals). The fixture is created once for the class (#2817).
 */
#[ShareSetUpBeforeClassChanges]
final class GeographicSegmentProfileCellSuppressionTest extends DatabaseKernelTestCase
{
    use CreatesDataForTheClass;

    private static int $creatorId = 0;

    private static int $stateId = 0;

    private static int $originId = 0;

    /** @var array<string, int> */
    private static array $hospitalIds = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::createDataForTheClass(static function (): void {
            self::seed();
        });
    }

    public function testPartitionHidesTheSmallCellAndTheSmallestShownCell(): void
    {
        $profile = $this->build(null, GeographicSegmentProfileDimension::Overview, new CellSuppressionContext([]));

        self::assertFalse($profile->suppressed);
        self::assertSame(43, $profile->segmentCases);
        // [label, count, share, hidden text]; inpatient has one hospital, so outpatient (12 < 25) is hidden as well.
        self::assertSame([
            ['label.urgency.emergency', 25, 58.1, null],
            ['label.urgency.inpatient', null, null, '< 3 hospitals'],
            ['label.urgency.outpatient', null, null, 'hidden'],
        ], $this->rows($profile->groups[0]));
        self::assertSame([
            ['label.gender.male', 25, 58.1, null],
            ['label.gender.female', 18, 41.9, null],
            ['label.gender.other', 0, 0.0, null],
        ], $this->rows($profile->groups[1]));
    }

    public function testAdministratorsSeeEveryCell(): void
    {
        $profile = $this->build(null, GeographicSegmentProfileDimension::Overview, CellSuppressionContext::none());

        self::assertSame([
            ['label.urgency.emergency', 25, 58.1, null],
            ['label.urgency.inpatient', 6, 14.0, null],
            ['label.urgency.outpatient', 12, 27.9, null],
        ], $this->rows($profile->groups[0]));
    }

    public function testResourcesAreSingleCellsAndOwnHospitalsAreShown(): void
    {
        $foreign = $this->build(null, GeographicSegmentProfileDimension::Resources, new CellSuppressionContext([]));
        // Resus: 10 cases of H1 only. Cath lab: no case, always shown; no secondary suppression for single cells.
        self::assertSame([
            ['statistics.distribution.dim.requires_resus', null, null, '< 3 hospitals'],
            ['statistics.distribution.dim.requires_cathlab', 0, 0.0, null],
        ], $this->rows($foreign->groups[0]));

        $own = $this->build(null, GeographicSegmentProfileDimension::Resources, new CellSuppressionContext([$this->id('H1')]));
        // 10 / 43 = 23.3 %.
        self::assertSame(
            ['statistics.distribution.dim.requires_resus', 10, 23.3, null],
            $this->rows($own->groups[0])[0],
        );
    }

    public function testSegmentOfOneHospitalIsSuppressedAndReferenceCellsAreChecked(): void
    {
        // 12 emergency cases from origin P, all to H1: the segment "origin P" has one hospital.
        $originP = DispatchAreaFactory::createOne(['name' => 'GeoCellP', 'state' => self::entity(State::class, self::$stateId)]);
        self::allocate('H1', 12, AllocationUrgency::EMERGENCY, AllocationGender::MALE, false, $originP);

        $segmentP = $this->build(GeographicSegment::originArea((int) $originP->getId()), GeographicSegmentProfileDimension::Overview, new CellSuppressionContext([]));
        self::assertTrue($segmentP->suppressed);
        self::assertSame([], $segmentP->groups);
        self::assertFalse($this->build(GeographicSegment::originArea((int) $originP->getId()), GeographicSegmentProfileDimension::Overview, CellSuppressionContext::none())->suppressed);

        // Segment O is the table above; the reference (O and P, 55 cases) has emergency 37, inpatient 6 (H3 only),
        // outpatient 12: inpatient and outpatient are hidden on the reference side too.
        $segmentO = $this->build(GeographicSegment::originArea(self::$originId), GeographicSegmentProfileDimension::Overview, new CellSuppressionContext([]));
        self::assertFalse($segmentO->suppressed);
        self::assertSame(
            [
                ['label.urgency.emergency', null, '67.3'],
                ['label.urgency.inpatient', '< 3 hospitals', null],
                ['label.urgency.outpatient', 'hidden', null],
            ],
            array_map(
                static fn (GeographicSegmentDistributionRow $row): array => [
                    $row->labelTranslationKey,
                    $row->referenceHiddenLabel,
                    null === $row->referencePercent ? null : number_format($row->referencePercent, 1),
                ],
                $segmentO->groups[0]->rows,
            ),
        );
        // A hidden side leaves the delta out.
        self::assertNull($segmentO->groups[0]->rows[1]->deltaPp);
    }

    /** #2869: the whole area has 43 valid transport times of 15 minutes from 3 hospitals. */
    public function testMedianTransportIsShownWithItsNumberOfValues(): void
    {
        $profile = $this->build(null, GeographicSegmentProfileDimension::Overview, new CellSuppressionContext([]));

        self::assertSame(15.0, $profile->medianTransportMinutes);
        self::assertSame(43, $profile->medianTransportObservations);
        self::assertNull($profile->medianTransportSuppressionLabel);
    }

    /**
     * #2869: origin Q sends 4 emergency cases to each of H1, H2 and H3 (12 cases, 3 hospitals: the segment passes), but
     * only 2 cases per hospital have a valid transport time: 6 values, so the median is hidden with the values text.
     */
    public function testMedianTransportFromTooFewValuesIsHidden(): void
    {
        $originQ = DispatchAreaFactory::createOne(['name' => 'GeoCellQ', 'state' => self::entity(State::class, self::$stateId)]);
        foreach (['H1', 'H2', 'H3'] as $name) {
            self::allocate($name, 2, AllocationUrgency::EMERGENCY, AllocationGender::MALE, false, $originQ);
            self::allocate($name, 2, AllocationUrgency::EMERGENCY, AllocationGender::MALE, false, $originQ, validTransport: false);
        }
        $segment = GeographicSegment::originArea((int) $originQ->getId());

        $restricted = $this->build($segment, GeographicSegmentProfileDimension::Overview, new CellSuppressionContext([]));
        self::assertFalse($restricted->suppressed);
        self::assertSame(12, $restricted->segmentCases);
        self::assertNull($restricted->medianTransportMinutes);
        self::assertSame('< 10 values', $restricted->medianTransportSuppressionLabel);

        $administrator = $this->build($segment, GeographicSegmentProfileDimension::Overview, CellSuppressionContext::none());
        self::assertSame(15.0, $administrator->medianTransportMinutes);
        self::assertSame(6, $administrator->medianTransportObservations);
    }

    public function testAgeAndFeatureCellsCarryTheirHospitals(): void
    {
        $query = self::getContainer()->get(GeographicSegmentDistributionQuery::class);
        $all = [$this->id('H1'), $this->id('H2'), $this->id('H3')];
        sort($all);

        $age = $query->hospitalsByCell(null, null, new StatisticsScopeCriteria(null), null, null, null, CaseFlowDispatchAreaMatch::Related, GeographicSegmentProfileDimension::Age);
        self::assertSame($all, $age['segment.total']);
        self::assertSame([$this->id('H3')], $age['segment.age.0_17']);
        self::assertSame($all, $age['reference.age.40_49']);
        self::assertSame([], $age['segment.age.90_99']);

        $features = $query->hospitalsByCell(null, null, new StatisticsScopeCriteria(null), null, null, null, CaseFlowDispatchAreaMatch::Related, GeographicSegmentProfileDimension::Features);
        self::assertSame([$this->id('H1')], $features['segment.cpr']);
        self::assertArrayNotHasKey('segment.age.0_17', $features);

        // Age groups are a partition: 0–17 (6 cases, one hospital) is hidden, so the smallest other group is too.
        $profile = $this->build(null, GeographicSegmentProfileDimension::Age, new CellSuppressionContext([]));
        $rows = array_filter($this->rows($profile->groups[0]), static fn (array $row): bool => null !== $row[3] || 0 !== $row[1]);
        self::assertSame([
            ['stats.benchmark.age_group.0_17', null, null, '< 3 hospitals'],
            ['stats.benchmark.age_group.40_49', null, null, 'hidden'],
        ], array_values($rows));
    }

    public function testImpossibleScopeReadsNoHospitals(): void
    {
        self::bootKernel();
        $noHospitals = new StatisticsScopeCriteria([]);

        self::assertSame([], self::getContainer()->get(GeographicSegmentDistributionQuery::class)->hospitalsByCell(
            null, null, $noHospitals, null, null, null, CaseFlowDispatchAreaMatch::Related, GeographicSegmentProfileDimension::Overview,
        ));
        self::assertSame([], self::getContainer()->get(CaseFlowCasesPerHospitalQuery::class)->fetch(
            null, null, $noHospitals, null, null, CaseFlowDispatchAreaMatch::Related,
        ));
    }

    private function build(?GeographicSegment $segment, GeographicSegmentProfileDimension $dimension, CellSuppressionContext $cells): GeographicSegmentProfileView
    {
        return self::getContainer()->get(GeographicSegmentProfileService::class)->build(
            new CaseFlowCriteria(
                new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::AllTime),
                new StatisticsScopeCriteria(null),
                new StatisticsPeriodBounds(null),
                CaseFlowMode::SystemFlow,
            ),
            new GeographicSegmentCatalog([]),
            $segment,
            $dimension,
            $cells,
        );
    }

    private static function seed(): void
    {
        $creator = UserFactory::createOne(['username' => 'geo-cell-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'GeoCellState']);
        $origin = DispatchAreaFactory::createOne(['name' => 'GeoCellO', 'state' => $state]);
        SpecialityFactory::createOne(['name' => 'GeoCellSpec']);
        DepartmentFactory::createOne(['name' => 'GeoCellDept']);
        AssignmentFactory::createOne(['name' => 'GeoCellAssign']);
        IndicationRawFactory::createOne(['name' => 'GeoCellRaw', 'code' => 925_162]);
        self::$creatorId = (int) $creator->getId();
        self::$stateId = (int) $state->getId();
        self::$originId = (int) $origin->getId();

        foreach (['H1', 'H2', 'H3'] as $name) {
            self::$hospitalIds[$name] = (int) HospitalFactory::createOne([
                'name' => 'GeoCell'.$name,
                'state' => $state,
                'dispatchArea' => $origin,
                'owner' => $creator,
            ])->getId();
        }

        self::allocate('H1', 10, AllocationUrgency::EMERGENCY, AllocationGender::MALE, true);
        self::allocate('H2', 10, AllocationUrgency::EMERGENCY, AllocationGender::MALE, false);
        self::allocate('H3', 5, AllocationUrgency::EMERGENCY, AllocationGender::MALE, false);
        self::allocate('H3', 6, AllocationUrgency::INPATIENT, AllocationGender::FEMALE, false);
        foreach (['H1', 'H2', 'H3'] as $name) {
            self::allocate($name, 4, AllocationUrgency::OUTPATIENT, AllocationGender::FEMALE, false);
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

    private static function allocate(
        string $hospital,
        int $count,
        AllocationUrgency $urgency,
        AllocationGender $gender,
        bool $resus,
        ?DispatchArea $origin = null,
        bool $validTransport = true,
    ): void {
        $hospitalEntity = self::entity(Hospital::class, self::$hospitalIds[$hospital]);
        $import = ImportFactory::createOne([
            'name' => 'GeoCellImport'.bin2hex(random_bytes(3)),
            'hospital' => $hospitalEntity,
            'createdBy' => self::entity(User::class, self::$creatorId),
        ]);
        AllocationFactory::createMany($count, [
            'import' => $import,
            'hospital' => $hospitalEntity,
            'state' => self::entity(State::class, self::$stateId),
            'dispatchArea' => $origin ?? self::entity(DispatchArea::class, self::$originId),
            'urgency' => $urgency,
            'gender' => $gender,
            // Inpatients are 12 years old, everybody else 40.
            'age' => AllocationUrgency::INPATIENT === $urgency ? 12 : 40,
            'requiresResus' => $resus,
            'isCPR' => $resus,
            'requiresCathlab' => false,
            'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
            // An invalid transport time arrives before the allocation was created (#2869).
            'arrivalAt' => new \DateTimeImmutable($validTransport ? '2026-04-01 09:15:00' : '2026-04-01 08:55:00'),
        ]);
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());
    }

    private function id(string $name): int
    {
        return self::$hospitalIds[$name];
    }

    /**
     * @return list<array{string, ?int, ?float, ?string}>
     */
    private function rows(GeographicSegmentDistributionGroup $group): array
    {
        return array_map(
            static fn (GeographicSegmentDistributionRow $row): array => [
                $row->labelTranslationKey,
                $row->count,
                $row->segmentPercent,
                $row->hiddenLabel,
            ],
            $group->rows,
        );
    }
}
