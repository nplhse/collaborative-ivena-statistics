<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\Mapping\StatisticsAgeGroupFilter;
use App\Statistics\Application\StatisticsDrawerFilterFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

final class StatisticsDrawerFilterFactoryTest extends TestCase
{
    private StatisticsDrawerFilterFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new StatisticsDrawerFilterFactory();
    }

    public function testEmptyQueryProducesInactiveFilter(): void
    {
        $filter = $this->factory->fromQuery($this->queryBag([]));

        self::assertFalse($filter->isActive());
        self::assertNull($filter->gender);
        self::assertNull($filter->urgency);
        self::assertNull($filter->requiresResus);
    }

    public function testParsesScalarFilters(): void
    {
        $filter = $this->factory->fromQuery($this->queryBag([
            'gender' => '2',
            'urgency' => '1',
            'age_group' => 'over_65',
            'requiresResus' => '1',
            'department' => '12',
            'speciality' => '34',
            'infection' => '7',
        ]));

        self::assertTrue($filter->isActive());
        self::assertSame(2, $filter->gender);
        self::assertSame(1, $filter->urgency);
        self::assertSame('over_65', $filter->ageGroup);
        self::assertSame(12, $filter->department);
        self::assertSame(34, $filter->speciality);
        self::assertSame(7, $filter->infection);
        self::assertTrue($filter->isInfectious);
    }

    public function testParsesBooleanCheckboxFilters(): void
    {
        $filter = $this->factory->fromQuery($this->queryBag([
            'requiresResus' => '1',
            'isCPR' => '0',
            'isInfectious' => 'true',
        ]));

        self::assertTrue($filter->requiresResus);
        self::assertFalse($filter->isCpr);
        self::assertTrue($filter->isInfectious);
    }

    public function testParsesDepartmentWasClosedFilter(): void
    {
        $filter = $this->factory->fromQuery($this->queryBag([
            'departmentWasClosed' => '1',
        ]));

        self::assertTrue($filter->isActive());
        self::assertTrue($filter->departmentWasClosed);
    }

    public function testParsesInfectiousAbsence(): void
    {
        $legacy = $this->factory->fromQuery($this->queryBag([
            'isInfectious' => '0',
        ]));

        self::assertTrue($legacy->isActive());
        self::assertFalse($legacy->isInfectious);

        $none = $this->factory->fromQuery($this->queryBag([
            'infection' => 'none',
        ]));

        self::assertTrue($none->isActive());
        self::assertFalse($none->isInfectious);
        self::assertNull($none->infection);
    }

    public function testParsesInfectiousAny(): void
    {
        $filter = $this->factory->fromQuery($this->queryBag([
            'infection' => 'any',
        ]));

        self::assertTrue($filter->isInfectious);
        self::assertNull($filter->infection);
    }

    public function testIgnoresInvalidValues(): void
    {
        $filter = $this->factory->fromQuery($this->queryBag([
            'gender' => '0',
            'urgency' => '9',
            'age_group' => '   ',
        ]));

        self::assertFalse($filter->isActive());
        self::assertNull($filter->gender);
        self::assertNull($filter->urgency);
        self::assertNull($filter->ageGroup);
    }

    public function testParsesAggregateAgeGroups(): void
    {
        $filter = $this->factory->fromQuery($this->queryBag([
            'age_group' => StatisticsAgeGroupFilter::OVER_80,
        ]));

        self::assertTrue($filter->isActive());
        self::assertSame(StatisticsAgeGroupFilter::OVER_80, $filter->ageGroup);
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return InputBag<string>
     */
    private function queryBag(array $parameters): InputBag
    {
        return (new Request($parameters))->query;
    }

    public function testIgnoresUnknownAgeGroups(): void
    {
        foreach (['0_18', 'unknown', 'foo'] as $value) {
            $filter = $this->factory->fromQuery($this->queryBag(['age_group' => $value]));

            self::assertNull($filter->ageGroup, $value);
            self::assertFalse($filter->isActive(), $value);
        }
    }

    /**
     * #1041: the monthly report links keep its filter, so the query written by the DTO must parse back to it.
     */
    public function testQueryParamsParseBackToTheSameFilter(): void
    {
        $filters = [
            new StatisticsDrawerFilter(),
            new StatisticsDrawerFilter(gender: 2, urgency: 1, ageGroup: 'over_65', department: 12, speciality: 34),
            new StatisticsDrawerFilter(requiresResus: true, isShock: false, isCpr: true, departmentWasClosed: false),
            new StatisticsDrawerFilter(isInfectious: true, infection: 7),
            new StatisticsDrawerFilter(isInfectious: false),
        ];

        foreach ($filters as $filter) {
            $params = array_map(strval(...), $filter->toQueryParams());
            self::assertEquals($filter, $this->factory->fromQuery($this->queryBag($params)));
        }
        self::assertSame(['isInfectious' => 0], new StatisticsDrawerFilter(isInfectious: false)->toQueryParams());
        self::assertSame(['infection' => 7], new StatisticsDrawerFilter(isInfectious: true, infection: 7)->toQueryParams());
    }

    public function testWithDepartmentWasClosedKeepsTheOtherFields(): void
    {
        $filter = new StatisticsDrawerFilter(urgency: 1, infection: 7, departmentWasClosed: false)->withDepartmentWasClosed(true);

        self::assertEquals(new StatisticsDrawerFilter(urgency: 1, infection: 7, departmentWasClosed: true), $filter);
    }
}
