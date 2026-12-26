<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\GenericAnalysis\Infrastructure\Query;

use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\GenericAnalysis\Infrastructure\Query\GenericHospitalScopeSqlFilter;
use Doctrine\DBAL\ArrayParameterType;
use PHPUnit\Framework\TestCase;

final class GenericHospitalScopeSqlFilterTest extends TestCase
{
    private GenericHospitalScopeSqlFilter $filter;

    protected function setUp(): void
    {
        $this->filter = new GenericHospitalScopeSqlFilter();
    }

    public function testPublicScopeHasNoHospitalIdFilter(): void
    {
        [$conditions, $params] = $this->filter->applyHospitalScope(StatisticsScopeCriteria::public());

        self::assertSame(['1 = 1'], $conditions);
        self::assertSame([], $params);
    }

    public function testHospitalIdsScope(): void
    {
        [$conditions, $params] = $this->filter->applyHospitalScope(new StatisticsScopeCriteria([5, 9]));

        self::assertContains('h.id IN (:scope_hospital_ids)', $conditions);
        self::assertSame([5, 9], $params['scope_hospital_ids']);
    }

    public function testEmptyHospitalIdsScopeIsUnsatisfiable(): void
    {
        [$conditions] = $this->filter->applyHospitalScope(new StatisticsScopeCriteria([]));

        self::assertContains('1 = 0', $conditions);
    }

    public function testDispatchAreaScopeFiltersHospitalsViaProjectionOrigin(): void
    {
        [$conditions, $params] = $this->filter->applyHospitalScope(
            new StatisticsScopeCriteria(hospitalIds: null, dispatchAreaId: 17),
        );

        self::assertContains(
            'h.id IN (SELECT DISTINCT asp.hospital_id FROM allocation_stats_projection asp WHERE asp.dispatch_area_id = :scope_dispatch_area_id)',
            $conditions,
        );
        self::assertSame(17, $params['scope_dispatch_area_id']);
    }

    public function testLocationScopeKeepsOnlyHospitalsOfTheseLocations(): void
    {
        [$conditions, $params] = $this->filter->applyHospitalScope(new StatisticsScopeCriteria(null, locationCodes: [1, 3]));

        self::assertSame(['1 = 1', 'h.location IN (:scope_location_values)'], $conditions);
        self::assertSame(['scope_location_values' => ['Urban', 'Rural']], $params);
        self::assertSame(['scope_location_values' => ArrayParameterType::STRING], $this->filter->parameterTypes($params));
    }

    public function testTierScopeKeepsOnlyHospitalsOfTheseTiers(): void
    {
        [$conditions, $params] = $this->filter->applyHospitalScope(new StatisticsScopeCriteria(null, tierCodes: [1, 3]));

        self::assertSame(['1 = 1', 'h.tier IN (:scope_tier_values)'], $conditions);
        self::assertSame(['scope_tier_values' => ['Basic', 'Full']], $params);
        self::assertSame(['scope_tier_values' => ArrayParameterType::STRING], $this->filter->parameterTypes($params));
    }
}
