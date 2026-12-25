<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\CaseFlow;

use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\CaseFlow\Infrastructure\Query\CaseFlowDestinationStructureQuery;
use App\Statistics\CaseFlow\Infrastructure\Query\Dto\CaseFlowDestinationPoolRow;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;

/**
 * Fixture in March 2026:
 * - hospital A (large, tier code 3 = full, location code 1 = urban): 3 cases,
 * - hospital B (small, no tier or location code in the projection): 2 cases,
 * - hospital A has one more case in February, outside the period,
 * - hospital C (medium, in state 2) has one case in March and is outside the hospital scope.
 *
 * Expected by hand for A and B in March: by tier 3 → 3 cases, unknown → 2; by location 1 → 3, unknown → 2;
 * by size Large → 3, Small → 2. Each pool has one hospital.
 */
final class CaseFlowDestinationStructureQueryTest extends DatabaseKernelTestCase
{
    use InsertsProjectionRowsTrait;

    private \DateTimeImmutable $from;
    private \DateTimeImmutable $toExclusive;

    /** @var array{A: int, B: int, C: int} */
    private array $hospitals;

    public function testCasesAndHospitalsPerTierWithMissingCodesAsUnknown(): void
    {
        $rows = $this->query()->fetchByTier($this->from, $this->toExclusive, $this->scope());

        self::assertSame([['3', 3, 1], ['unknown', 2, 1]], $this->pools($rows));
    }

    public function testCasesAndHospitalsPerLocation(): void
    {
        $rows = $this->query()->fetchByLocation($this->from, $this->toExclusive, $this->scope());

        self::assertSame([['1', 3, 1], ['unknown', 2, 1]], $this->pools($rows));
    }

    public function testCasesAndHospitalsPerSizeFromTheHospitalMasterData(): void
    {
        $rows = $this->query()->fetchBySize($this->from, $this->toExclusive, $this->scope());

        self::assertSame([['Large', 3, 1], ['Small', 2, 1]], $this->pools($rows));
    }

    public function testWithoutPeriodTheFebruaryCaseCounts(): void
    {
        $rows = $this->query()->fetchBySize(null, null, $this->scope());

        self::assertSame([['Large', 4, 1], ['Small', 2, 1]], $this->pools($rows));
    }

    public function testAnOriginStateReplacesTheHospitalScope(): void
    {
        $rows = $this->query()->fetchBySize($this->from, $this->toExclusive, $this->scope(), originStateId: 2);

        self::assertSame([['Medium', 1, 1]], $this->pools($rows));
    }

    public function testPoolsWithTheSameCountAreInTheOrderOfTheirKey(): void
    {
        $this->insertProjectionRow('2026-03-08 08:00:00', ['hospital_id' => $this->hospitals['B'], 'hospital_tier_code' => 1]);
        $this->insertProjectionRow('2026-03-09 08:00:00', ['hospital_id' => $this->hospitals['B'], 'hospital_tier_code' => 1]);

        $rows = $this->query()->fetchByTier($this->from, $this->toExclusive, $this->scope());

        self::assertSame([['3', 3, 1], ['1', 2, 1], ['unknown', 2, 1]], $this->pools($rows));
    }

    public function testAnEmptyHospitalScopeHasNoPools(): void
    {
        self::assertSame([], $this->query()->fetchByTier($this->from, $this->toExclusive, new StatisticsScopeCriteria([])));
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        $this->from = new \DateTimeImmutable('2026-03-01 00:00:00');
        $this->toExclusive = new \DateTimeImmutable('2026-04-01 00:00:00');
        $this->hospitals = [
            'A' => (int) HospitalFactory::createOne(['size' => HospitalSize::LARGE])->getId(),
            'B' => (int) HospitalFactory::createOne(['size' => HospitalSize::SMALL])->getId(),
            'C' => (int) HospitalFactory::createOne(['size' => HospitalSize::MEDIUM])->getId(),
        ];

        $a = ['hospital_id' => $this->hospitals['A'], 'hospital_tier_code' => 3, 'hospital_location_code' => 1];
        $b = ['hospital_id' => $this->hospitals['B'], 'hospital_tier_code' => null, 'hospital_location_code' => null];
        $this->insertProjectionRow('2026-03-02 08:00:00', $a);
        $this->insertProjectionRow('2026-03-10 08:00:00', $a);
        $this->insertProjectionRow('2026-03-31 23:59:00', $a);
        $this->insertProjectionRow('2026-02-28 23:59:00', $a);
        $this->insertProjectionRow('2026-03-05 08:00:00', $b);
        $this->insertProjectionRow('2026-03-06 08:00:00', $b);
        $this->insertProjectionRow('2026-03-07 08:00:00', ['hospital_id' => $this->hospitals['C'], 'state_id' => 2]);
    }

    private function query(): CaseFlowDestinationStructureQuery
    {
        return self::getContainer()->get(CaseFlowDestinationStructureQuery::class);
    }

    private function scope(): StatisticsScopeCriteria
    {
        return new StatisticsScopeCriteria([$this->hospitals['A'], $this->hospitals['B']]);
    }

    /**
     * @param list<CaseFlowDestinationPoolRow> $rows
     *
     * @return list<array{string, int, int}>
     */
    private function pools(array $rows): array
    {
        return array_map(static fn (CaseFlowDestinationPoolRow $row): array => [$row->poolKey, $row->caseCount, $row->hospitalCount], $rows);
    }
}
