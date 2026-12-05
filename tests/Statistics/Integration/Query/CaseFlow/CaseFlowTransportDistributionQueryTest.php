<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\CaseFlow;

use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowTransportDistributionQuery;
use App\Statistics\CaseFlow\Infrastructure\Query\Dto\CaseFlowBucketRow;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;

/**
 * Fixture for hospital 101 in March 2026, transport times in minutes: 9, 10, 19, 20, 75 and one without
 * transport time. Buckets are half-open: 9 → under_10; 10 and 19 → 10_20; 20 → 20_30; 75 → over_60.
 * One more case in February and one case of hospital 102 do not count.
 */
final class CaseFlowTransportDistributionQueryTest extends DatabaseKernelTestCase
{
    use InsertsProjectionRowsTrait;

    public function testCasesPerTransportTimeBucketMostFrequentFirst(): void
    {
        $rows = $this->fetch(new StatisticsScopeCriteria([101]));

        self::assertSame(['10_20', 2], [$rows[0]->bucketKey, $rows[0]->caseCount]);
        self::assertEqualsCanonicalizing(
            [['10_20', 2], ['under_10', 1], ['20_30', 1], ['over_60', 1], ['unknown', 1]],
            array_map(static fn (CaseFlowBucketRow $row): array => [$row->bucketKey, $row->caseCount], $rows),
        );
    }

    public function testAnOriginStateReplacesTheHospitalScope(): void
    {
        $rows = $this->fetch(new StatisticsScopeCriteria([101]), originStateId: 2);

        self::assertEquals([new CaseFlowBucketRow('20_30', 1)], $rows);
    }

    public function testAnEmptyHospitalScopeHasNoBuckets(): void
    {
        self::assertSame([], $this->fetch(new StatisticsScopeCriteria([])));
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        foreach ([9, 10, 19, 20, 75, null] as $day => $minutes) {
            $this->insertProjectionRow(sprintf('2026-03-%02d 08:00:00', $day + 1), ['hospital_id' => 101, 'transport_time_minutes' => $minutes]);
        }
        $this->insertProjectionRow('2026-02-27 08:00:00', ['hospital_id' => 101, 'transport_time_minutes' => 5]);
        $this->insertProjectionRow('2026-03-15 08:00:00', ['hospital_id' => 102, 'state_id' => 2, 'transport_time_minutes' => 25]);
    }

    /**
     * @return list<CaseFlowBucketRow>
     */
    private function fetch(StatisticsScopeCriteria $scope, ?int $originStateId = null): array
    {
        return self::getContainer()->get(CaseFlowTransportDistributionQuery::class)->fetchTransportTime(
            new \DateTimeImmutable('2026-03-01 00:00:00'),
            new \DateTimeImmutable('2026-04-01 00:00:00'),
            $scope,
            $originStateId,
        );
    }
}
