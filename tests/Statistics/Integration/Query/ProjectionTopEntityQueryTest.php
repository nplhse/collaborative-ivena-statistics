<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query;

use App\Allocation\Domain\Entity\Occasion;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Statistics\Infrastructure\Query\ProjectionTopEntityQuery;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;

/**
 * Ranking of the occasion column. Fixture in March 2026:
 * - "Traffic accident": 3 cases at hospital 101, 1 case at hospital 102 (dispatch area 7),
 * - no occasion: 2 cases at hospital 101,
 * - "Fall": 1 case at hospital 101, and 1 more in February outside the period.
 */
final class ProjectionTopEntityQueryTest extends DatabaseKernelTestCase
{
    use InsertsProjectionRowsTrait;

    private Occasion $traffic;
    private Occasion $fall;

    public function testRanksByCountWithTheMissingValueAsUnknownAndListsTheHospitals(): void
    {
        $rows = $this->fetch([101, 102], 10);

        self::assertSame([
            ['label' => 'Traffic accident', 'count' => 4, 'entityId' => $this->traffic->getId(), 'publicId' => $this->traffic->getPublicId()?->toRfc4122(), 'hospitalIds' => [101, 102]],
            ['label' => 'Unknown', 'count' => 2, 'entityId' => null, 'publicId' => null, 'hospitalIds' => [101]],
            ['label' => 'Fall', 'count' => 1, 'entityId' => $this->fall->getId(), 'publicId' => $this->fall->getPublicId()?->toRfc4122(), 'hospitalIds' => [101]],
        ], $rows);
    }

    public function testTheLimitCutsTheRanking(): void
    {
        self::assertSame(['Traffic accident', 'Unknown'], array_column($this->fetch([101, 102], 2), 'label'));
    }

    public function testARequiredEntityLeavesOutTheUnknownRow(): void
    {
        $rows = $this->fetch([101, 102], 10, requireJoinedEntity: true);

        self::assertSame([['Traffic accident', 4], ['Fall', 1]], array_map(static fn (array $row): array => [$row['label'], $row['count']], $rows));
    }

    public function testTheHospitalAndDispatchAreaScopesNarrowTheCounts(): void
    {
        self::assertSame([3, 2, 1], array_column($this->fetch([101], 10), 'count'));
        self::assertSame([['Traffic accident', 1, [102]]], array_map(
            static fn (array $row): array => [$row['label'], $row['count'], $row['hospitalIds']],
            $this->fetch(null, 10, dispatchAreaId: 7),
        ));
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        UserFactory::createOne();
        $this->traffic = OccasionFactory::createOne(['name' => 'Traffic accident']);
        $this->fall = OccasionFactory::createOne(['name' => 'Fall']);

        foreach ([1, 2, 3] as $day) {
            $this->insertProjectionRow(sprintf('2026-03-%02d 08:00:00', $day), ['hospital_id' => 101, 'occasion_id' => $this->traffic->getId()]);
        }
        $this->insertProjectionRow('2026-03-04 08:00:00', ['hospital_id' => 102, 'dispatch_area_id' => 7, 'occasion_id' => $this->traffic->getId()]);
        $this->insertProjectionRow('2026-03-05 08:00:00', ['hospital_id' => 101, 'occasion_id' => null]);
        $this->insertProjectionRow('2026-03-06 08:00:00', ['hospital_id' => 101, 'occasion_id' => null]);
        $this->insertProjectionRow('2026-03-07 08:00:00', ['hospital_id' => 101, 'occasion_id' => $this->fall->getId()]);
        $this->insertProjectionRow('2026-02-27 08:00:00', ['hospital_id' => 101, 'occasion_id' => $this->fall->getId()]);
    }

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{label: string, count: int, entityId: ?int, publicId: ?string, hospitalIds: list<int>}>
     */
    private function fetch(?array $hospitalIds, int $limit, ?int $dispatchAreaId = null, bool $requireJoinedEntity = false): array
    {
        return self::getContainer()->get(ProjectionTopEntityQuery::class)->fetchTopAggregates(
            new \DateTimeImmutable('2026-03-01 00:00:00'),
            new \DateTimeImmutable('2026-04-01 00:00:00'),
            $hospitalIds,
            $limit,
            'occasionId',
            Occasion::class,
            dispatchAreaId: $dispatchAreaId,
            requireJoinedEntity: $requireJoinedEntity,
        );
    }
}
