<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query;

use App\Allocation\Domain\Entity\Speciality;
use App\Allocation\Infrastructure\Factory\IndicationGroupFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\Infrastructure\Query\IndicationGroup\ProjectionTopIndicationGroupsQuery;
use App\Statistics\Infrastructure\Query\Privacy\CasesPerHospitalQuery;
use App\Statistics\Infrastructure\Query\ProjectionTimeSeriesQuery;
use App\Statistics\Infrastructure\Query\ProjectionTopEntityQuery;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;

/**
 * The top lists, counts and privacy counts behind the Insights overview are cached until the projection or a table
 * they read changes (#2317), with the same numbers as without the cache.
 *
 * Fixture: specialities Surgery and Neurology; indications T and S; group Trauma = {T}, group Stroke = {S}. Five
 * projection rows in March 2026:
 *
 * | row | hospital | speciality | indication |
 * |---|---|---|---|
 * | 1 | 10 | Surgery | T |
 * | 2 | 10 | Surgery | T |
 * | 3 | 20 | Surgery | S |
 * | 4 | 20 | Neurology | S |
 * | 5 | 20 | Neurology | S |
 *
 * Specialities: Surgery 3 (hospitals 10, 20), Neurology 2 (hospital 20). Groups: Stroke 3 (hospital 20), Trauma 2 (hospital 10). Cases per
 * hospital: 10 → 2, 20 → 3.
 */
final class InsightsResultCacheTest extends DatabaseKernelTestCase
{
    use InsertsProjectionRowsTrait;

    private const string FROM = '2026-01-01 00:00:00';

    private const string TO = '2026-04-01 00:00:00';

    private int $surgery;

    private int $neurology;

    private int $indicationT;

    private int $trauma;

    private int $stroke;

    public function testTopEntitiesComeFromTheCacheUntilTheProjectionChanges(): void
    {
        $first = $this->specialities();
        [$second, $aggregates] = $this->countingAggregates(fn (): array => $this->specialities());
        $this->insertRow(6, 10, $this->surgery, $this->indicationT);
        $afterWrite = $this->specialities();

        self::assertSame(
            [
                [['Cache Surgery', 3, [10, 20]], ['Cache Neurology', 2, [20]]],
                [['Cache Surgery', 3, [10, 20]], ['Cache Neurology', 2, [20]]],
                0,
                [['Cache Surgery', 4, [10, 20]], ['Cache Neurology', 2, [20]]],
            ],
            [$first, $second, $aggregates, $afterWrite],
        );
    }

    public function testTopEntitiesFollowARenamedEntity(): void
    {
        $first = $this->specialities();
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE speciality SET name = 'Cache Neurology renamed' WHERE id = :id", ['id' => $this->neurology]);
        $afterRename = $this->specialities();

        self::assertSame(
            [
                [['Cache Surgery', 3, [10, 20]], ['Cache Neurology', 2, [20]]],
                [['Cache Surgery', 3, [10, 20]], ['Cache Neurology renamed', 2, [20]]],
            ],
            [$first, $afterRename],
        );
    }

    public function testTopEntitiesRejectAnUnknownEntityClass(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        self::getContainer()->get(ProjectionTopEntityQuery::class)->fetchTopAggregates(null, null, null, 10, 'specialityId', 'App\\NoSuchEntity');
    }

    public function testCountsComeFromTheCacheUntilTheProjectionChanges(): void
    {
        $count = fn (): int => self::getContainer()->get(ProjectionTimeSeriesQuery::class)->countCreatedInPeriod(new \DateTimeImmutable(self::FROM), new \DateTimeImmutable(self::TO), null);

        $first = $count();
        [$second, $aggregates] = $this->countingAggregates($count);
        $this->insertRow(6, 10, $this->surgery, $this->indicationT);
        $afterWrite = $count();

        self::assertSame([5, 5, 0, 6], [$first, $second, $aggregates, $afterWrite]);
    }

    public function testCasesPerHospitalComeFromTheCacheUntilTheProjectionChanges(): void
    {
        $cases = static function (): array {
            $cases = self::getContainer()->get(CasesPerHospitalQuery::class)->fetch(
                StatisticsScopeCriteria::public(),
                new StatisticsPeriodBounds(new \DateTimeImmutable(self::FROM), new \DateTimeImmutable(self::TO)),
            );
            ksort($cases);

            return $cases;
        };

        $first = $cases();
        [$second, $aggregates] = $this->countingAggregates($cases);
        $this->insertRow(6, 10, $this->surgery, $this->indicationT);
        $afterWrite = $cases();

        self::assertSame([[10 => 2, 20 => 3], [10 => 2, 20 => 3], 0, [10 => 3, 20 => 3]], [$first, $second, $aggregates, $afterWrite]);
    }

    public function testIndicationGroupsComeFromTheCacheAndFollowRenamesAndMembership(): void
    {
        $connection = self::getContainer()->get(Connection::class);

        $first = $this->indicationGroups();
        [$second, $aggregates] = $this->countingAggregates(fn (): array => $this->indicationGroups());
        $connection->executeStatement("UPDATE indication_group SET name = 'Cache Trauma renamed' WHERE id = :id", ['id' => $this->trauma]);
        $afterRename = $this->indicationGroups();
        // T also joins Stroke: Stroke now counts rows 1–5.
        $connection->insert('indication_group_indication_normalized', ['indication_group_id' => $this->stroke, 'indication_normalized_id' => $this->indicationT]);
        $afterMembership = $this->indicationGroups();

        self::assertSame(
            [
                [['Cache Stroke', 3, [20]], ['Cache Trauma', 2, [10]]],
                [['Cache Stroke', 3, [20]], ['Cache Trauma', 2, [10]]],
                0,
                [['Cache Stroke', 3, [20]], ['Cache Trauma renamed', 2, [10]]],
                [['Cache Stroke', 5, [10, 20]], ['Cache Trauma renamed', 2, [10]]],
            ],
            [$first, $second, $aggregates, $afterRename, $afterMembership],
        );
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        UserFactory::createOne();
        $this->surgery = (int) SpecialityFactory::createOne(['name' => 'Cache Surgery'])->getId();
        $this->neurology = (int) SpecialityFactory::createOne(['name' => 'Cache Neurology'])->getId();
        $indicationT = IndicationNormalizedFactory::createOne(['code' => 901, 'name' => 'Cache T']);
        $indicationS = IndicationNormalizedFactory::createOne(['code' => 902, 'name' => 'Cache S']);
        $this->indicationT = (int) $indicationT->getId();
        $this->trauma = (int) IndicationGroupFactory::createOne(['name' => 'Cache Trauma'])->addIndication($indicationT)->getId();
        $this->stroke = (int) IndicationGroupFactory::createOne(['name' => 'Cache Stroke'])->addIndication($indicationS)->getId();
        self::getContainer()->get('doctrine.orm.entity_manager')->flush();

        $rows = [
            [10, $this->surgery, $this->indicationT],
            [10, $this->surgery, $this->indicationT],
            [20, $this->surgery, (int) $indicationS->getId()],
            [20, $this->neurology, (int) $indicationS->getId()],
            [20, $this->neurology, (int) $indicationS->getId()],
        ];
        foreach ($rows as $index => [$hospital, $speciality, $indication]) {
            $this->insertRow($index + 1, $hospital, $speciality, $indication);
        }
    }

    private function insertRow(int $day, int $hospital, int $speciality, int $indication): void
    {
        $this->insertProjectionRow(sprintf('2026-03-%02d 10:00:00', $day), [
            'hospital_id' => $hospital,
            'speciality_id' => $speciality,
            'indication_normalized_id' => $indication,
        ]);
    }

    /**
     * @return list<array{string, int, list<int>}> label, cases, hospitals
     */
    private function specialities(): array
    {
        return array_map(
            static fn (array $row): array => [$row['label'], $row['count'], $row['hospitalIds']],
            self::getContainer()->get(ProjectionTopEntityQuery::class)->fetchTopAggregates(
                new \DateTimeImmutable(self::FROM),
                new \DateTimeImmutable(self::TO),
                null,
                10,
                'specialityId',
                Speciality::class,
                requireJoinedEntity: true,
            ),
        );
    }

    /**
     * @return list<array{string, int, list<int>}> label, cases, hospitals
     */
    private function indicationGroups(): array
    {
        return array_map(
            static fn (array $row): array => [$row['label'], $row['count'], $row['hospitalIds']],
            self::getContainer()->get(ProjectionTopIndicationGroupsQuery::class)->fetchTopGroupAggregates(
                new \DateTimeImmutable(self::FROM),
                new \DateTimeImmutable(self::TO),
                null,
                10,
            ),
        );
    }

    /**
     * Runs the call and counts the aggregate queries over the projection it sent; the cache lookup sends none.
     *
     * @template T
     *
     * @param \Closure(): T $call
     *
     * @return array{T, int}
     */
    private function countingAggregates(\Closure $call): array
    {
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();

        $result = $call();

        $aggregates = 0;
        foreach ($holder->getData() as $queries) {
            foreach ($queries as $query) {
                $sql = (string) $query['sql'];
                $aggregates += str_contains($sql, 'allocation_stats_projection') && str_contains($sql, 'COUNT(') ? 1 : 0;
            }
        }

        return [$result, $aggregates];
    }
}
