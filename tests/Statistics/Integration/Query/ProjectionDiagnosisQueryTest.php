<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query;

use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Statistics\Infrastructure\Query\ProjectionDiagnosisQuery;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;

/**
 * Ranking of the normalized indication. Fixture in March 2026:
 * - "Stroke": 2 cases at hospital 101, 1 case at hospital 102 (dispatch area 7),
 * - no indication: 2 cases at hospital 101,
 * - "STEMI": 1 case at hospital 101, and 1 more in February outside the period.
 */
final class ProjectionDiagnosisQueryTest extends DatabaseKernelTestCase
{
    use InsertsProjectionRowsTrait;

    private IndicationNormalized $stroke;
    private IndicationNormalized $stemi;

    public function testRanksByCountWithTheMissingIndicationAsUnknownAndListsTheHospitals(): void
    {
        $rows = $this->fetch([101, 102], 10);

        self::assertSame([
            ['label' => 'Stroke', 'count' => 3, 'indicationId' => $this->stroke->getId(), 'publicId' => $this->stroke->getPublicId()?->toRfc4122(), 'hospitalIds' => [101, 102]],
            ['label' => 'Unknown', 'count' => 2, 'indicationId' => null, 'publicId' => null, 'hospitalIds' => [101]],
            ['label' => 'STEMI', 'count' => 1, 'indicationId' => $this->stemi->getId(), 'publicId' => $this->stemi->getPublicId()?->toRfc4122(), 'hospitalIds' => [101]],
        ], $rows);
    }

    public function testTheLimitCutsTheRanking(): void
    {
        self::assertSame(['Stroke'], array_column($this->fetch([101, 102], 1), 'label'));
    }

    public function testTheHospitalAndDispatchAreaScopesNarrowTheCounts(): void
    {
        // Stroke and Unknown both have 2 cases at hospital 101; their order is not fixed.
        self::assertEqualsCanonicalizing([['Stroke', 2], ['Unknown', 2], ['STEMI', 1]], $this->labelsAndCounts($this->fetch([101], 10)));
        self::assertSame([['Stroke', 1]], $this->labelsAndCounts($this->fetch(null, 10, dispatchAreaId: 7)));
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        $this->stroke = IndicationNormalizedFactory::createOne(['name' => 'Stroke']);
        $this->stemi = IndicationNormalizedFactory::createOne(['name' => 'STEMI']);

        $this->insertProjectionRow('2026-03-01 08:00:00', ['hospital_id' => 101, 'indication_normalized_id' => $this->stroke->getId()]);
        $this->insertProjectionRow('2026-03-02 08:00:00', ['hospital_id' => 101, 'indication_normalized_id' => $this->stroke->getId()]);
        $this->insertProjectionRow('2026-03-03 08:00:00', ['hospital_id' => 102, 'dispatch_area_id' => 7, 'indication_normalized_id' => $this->stroke->getId()]);
        $this->insertProjectionRow('2026-03-04 08:00:00', ['hospital_id' => 101, 'indication_normalized_id' => null]);
        $this->insertProjectionRow('2026-03-05 08:00:00', ['hospital_id' => 101, 'indication_normalized_id' => null]);
        $this->insertProjectionRow('2026-03-06 08:00:00', ['hospital_id' => 101, 'indication_normalized_id' => $this->stemi->getId()]);
        $this->insertProjectionRow('2026-02-27 08:00:00', ['hospital_id' => 101, 'indication_normalized_id' => $this->stemi->getId()]);
    }

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{label: string, count: int, indicationId: ?int, publicId: ?string, hospitalIds: list<int>}>
     */
    private function fetch(?array $hospitalIds, int $limit, ?int $dispatchAreaId = null): array
    {
        return self::getContainer()->get(ProjectionDiagnosisQuery::class)->fetchTopDiagnosisAggregates(
            new \DateTimeImmutable('2026-03-01 00:00:00'),
            new \DateTimeImmutable('2026-04-01 00:00:00'),
            $hospitalIds,
            $limit,
            dispatchAreaId: $dispatchAreaId,
        );
    }

    /**
     * @param list<array{label: string, count: int}> $rows
     *
     * @return list<array{string, int}>
     */
    private function labelsAndCounts(array $rows): array
    {
        return array_map(static fn (array $row): array => [$row['label'], $row['count']], $rows);
    }
}
