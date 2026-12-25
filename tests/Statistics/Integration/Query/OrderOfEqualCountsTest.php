<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query;

use App\Allocation\Domain\Entity\Occasion;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationGroupFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowOriginDistributionQuery;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\ClosedDepartmentSliceQuery;
use App\Statistics\GeographicMap\Infrastructure\Query\GeographicDestinationHospitalQuery;
use App\Statistics\Infrastructure\Query\AllocationStatsProjectionScopeQuery;
use App\Statistics\Infrastructure\Query\IndicationGroup\ProjectionTopIndicationGroupsQuery;
use App\Statistics\Infrastructure\Query\Overview\OverviewQueryCriteria;
use App\Statistics\Infrastructure\Query\Overview\OverviewTopEntitiesBatchQuery;
use App\Statistics\Infrastructure\Query\ProjectionDiagnosisQuery;
use App\Statistics\Infrastructure\Query\ProjectionTopEntityQuery;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Entries with the same count are in the order of their name, then of their ID, and the entry without a value is last
 * (#3191). Every entry has one case. "Zeta" is created before "Alpha", so the order of the IDs is not the order of the
 * names, and the limit cuts between entries with the same count.
 */
final class OrderOfEqualCountsTest extends DatabaseKernelTestCase
{
    use InsertsProjectionRowsTrait;

    private int $zetaId;

    public function testTopEntities(): void
    {
        [$first, $second] = $this->seedOccasions();

        $rows = self::getContainer()->get(ProjectionTopEntityQuery::class)
            ->fetchTopAggregates(null, null, null, 3, 'occasionId', Occasion::class);

        self::assertSame([['Alpha', $first], ['Alpha', $second], ['Zeta', $this->zetaId]], array_map(
            static fn (array $row): array => [$row['label'], $row['entityId']],
            $rows,
        ));
    }

    public function testTopEntitiesOfTheOverview(): void
    {
        $this->seedOccasions();

        $rows = self::getContainer()->get(OverviewTopEntitiesBatchQuery::class)(new OverviewQueryCriteria(null, null, null), 4);

        self::assertSame(['Alpha', 'Alpha', 'Zeta', 'Unknown'], array_column($rows[OverviewTopEntitiesBatchQuery::DIMENSION_OCCASION], 'label'));
    }

    public function testRankingsOfTheClosedDepartmentAssignments(): void
    {
        [$first, $second] = $this->seedOccasions();

        $slice = self::getContainer()->get(ClosedDepartmentSliceQuery::class)
            ->fetchKinds(null, null, new StatisticsScopeCriteria(null), ['occasion']);

        self::assertSame([$first, $second, $this->zetaId, null], array_column($slice->occasions, 'id'));
    }

    public function testTopIndicationsAndIndicationGroups(): void
    {
        $user = UserFactory::createOne();
        foreach (['Zeta', 'Alpha'] as $name) {
            $indication = IndicationNormalizedFactory::createOne(['name' => $name]);
            IndicationGroupFactory::createOne(['name' => $name.' group', 'createdBy' => $user])->addIndication($indication);
            $this->insertProjectionRow('2026-03-01 08:00:00', ['indication_normalized_id' => $indication->getId()]);
        }
        $this->insertProjectionRow('2026-03-01 08:00:00', ['indication_normalized_id' => null]);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $indications = self::getContainer()->get(ProjectionDiagnosisQuery::class)->fetchTopDiagnosisAggregates(null, null, null, 2);
        $groups = self::getContainer()->get(ProjectionTopIndicationGroupsQuery::class)->fetchTopGroupAggregates(null, null, null, 1);

        self::assertSame(['Alpha', 'Zeta'], array_column($indications, 'label'));
        self::assertSame(['Alpha group'], array_column($groups, 'label'));
    }

    public function testOriginsAndDestinationHospitals(): void
    {
        $state = StateFactory::createOne();
        UserFactory::createOne();
        foreach (['Zeta', 'Alpha', 'Mike', 'Bravo'] as $name) {
            $area = DispatchAreaFactory::createOne(['name' => $name, 'state' => $state]);
            $hospital = HospitalFactory::createOne(['name' => $name, 'state' => $state, 'dispatchArea' => $area]);
            $this->insertProjectionRow('2026-03-01 08:00:00', ['hospital_id' => $hospital->getId(), 'dispatch_area_id' => $area->getId()]);
        }
        $scope = new StatisticsScopeCriteria(null);

        $origins = self::getContainer()->get(CaseFlowOriginDistributionQuery::class)->fetch(null, null, $scope);
        $hospitals = self::getContainer()->get(GeographicDestinationHospitalQuery::class)->fetch(null, null, $scope);

        self::assertSame(['Alpha', 'Bravo', 'Mike', 'Zeta'], array_column($origins, 'originName'));
        self::assertSame(['Alpha', 'Bravo', 'Mike', 'Zeta'], array_column($hospitals, 'name'));
    }

    public function testTheComparisonGroupIsTheOneWithTheLowestLocationAndTierCode(): void
    {
        foreach ([[3, 3], [3, 1], [2, 2], [2, 1], [1, 3], [1, 2]] as [$location, $tier]) {
            $this->insertProjectionRow('2026-03-01 08:00:00', ['hospital_id' => 101, 'hospital_location_code' => $location, 'hospital_tier_code' => $tier]);
        }

        self::assertSame(
            ['location' => 1, 'tier' => 2],
            self::getContainer()->get(AllocationStatsProjectionScopeQuery::class)->dominantLocationTierForHospitalIds([101]),
        );
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
    }

    /**
     * @return array{int, int} the IDs of the two entries named "Alpha"
     */
    private function seedOccasions(): array
    {
        UserFactory::createOne();
        $ids = [];
        foreach (['Zeta', 'Alpha', 'Alpha'] as $name) {
            $ids[] = (int) OccasionFactory::createOne(['name' => $name])->getId();
        }
        foreach ([null, ...$ids] as $id) {
            $this->insertProjectionRow('2026-03-01 08:00:00', ['occasion_id' => $id, 'department_was_closed' => true]);
        }
        $this->zetaId = $ids[0];

        return [$ids[1], $ids[2]];
    }
}
