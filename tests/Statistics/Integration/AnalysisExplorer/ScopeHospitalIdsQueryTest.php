<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer;

use App\Statistics\AnalysisExplorer\Infrastructure\Query\ScopeHospitalIdsQuery;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;

/**
 * The hospitals with cases in a scope, for the reference comparison. Fixture:
 * hospital 103 (2 cases, dispatch area 7, urban = location code 1), hospital 101 (1 case, dispatch area 7, rural = 3),
 * hospital 102 (1 case, dispatch area 8, urban). Hospitals without cases do not appear.
 */
final class ScopeHospitalIdsQueryTest extends DatabaseKernelTestCase
{
    use InsertsProjectionRowsTrait;

    public function testThePublicScopeListsEveryHospitalWithCasesOnceInOrder(): void
    {
        self::assertSame([101, 102, 103], $this->hospitalIds(StatisticsScopeCriteria::public()));
    }

    public function testTheScopeCriteriaNarrowTheList(): void
    {
        self::assertSame([101, 103], $this->hospitalIds(new StatisticsScopeCriteria(null, dispatchAreaId: 7)));
        self::assertSame([102, 103], $this->hospitalIds(new StatisticsScopeCriteria(null, locationCodes: [1])));
        self::assertSame([103], $this->hospitalIds(new StatisticsScopeCriteria([103, 104])));
    }

    public function testAnEmptyHospitalListGivesNoHospitals(): void
    {
        self::assertSame([], $this->hospitalIds(new StatisticsScopeCriteria([])));
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        $this->insertProjectionRow('2026-03-01 08:00:00', ['hospital_id' => 103, 'dispatch_area_id' => 7, 'hospital_location_code' => 1]);
        $this->insertProjectionRow('2026-03-02 08:00:00', ['hospital_id' => 103, 'dispatch_area_id' => 7, 'hospital_location_code' => 1]);
        $this->insertProjectionRow('2026-03-03 08:00:00', ['hospital_id' => 101, 'dispatch_area_id' => 7, 'hospital_location_code' => 3]);
        $this->insertProjectionRow('2026-03-04 08:00:00', ['hospital_id' => 102, 'dispatch_area_id' => 8, 'hospital_location_code' => 1]);
    }

    /**
     * @return list<int>
     */
    private function hospitalIds(StatisticsScopeCriteria $scope): array
    {
        return self::getContainer()->get(ScopeHospitalIdsQuery::class)->hospitalIds($scope);
    }
}
