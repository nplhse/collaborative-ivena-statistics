<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\Mapping\StatisticsAgeGroupFilter;
use App\Statistics\Application\StatisticsDrawerFilterFactory;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testUnknownFlagValuesSetNoFilter(): void
    {
        // #2822: only 1/0 and true/false are flags; "on" or text used to count as "no".
        $filter = $this->factory->fromQuery($this->queryBag([
            'requiresResus' => 'on',
            'isShock' => 'abc',
            'departmentWasClosed' => 'false',
        ]));

        self::assertNull($filter->requiresResus);
        self::assertNull($filter->isShock);
        self::assertFalse($filter->departmentWasClosed);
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

    /**
     * #1041: a page about one speciality does not offer the speciality field; a value in the URL is dropped, the
     * other fields stay, and the request itself is not changed.
     */
    public function testFromRequestDropsTheIgnoredKeysOnly(): void
    {
        $request = new Request(['speciality' => '34', 'department' => '12', 'urgency' => '1']);

        $filter = $this->factory->fromRequest($request, ['speciality']);

        self::assertNull($filter->speciality);
        self::assertSame(12, $filter->department);
        self::assertSame(1, $filter->urgency);
        self::assertSame('34', $request->query->get('speciality'));
        self::assertSame(34, $this->factory->fromRequest($request)->speciality);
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

    public function testIgnoresUnknownGenderAndNumbersBeyondTheIntegerRange(): void
    {
        $filter = $this->factory->fromQuery($this->queryBag([
            'gender' => '4',
            'department' => '99999999999',
            'speciality' => '1.5',
            'infection' => '99999999999',
        ]));

        self::assertEquals(new StatisticsDrawerFilter(), $filter);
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
        return new Request($parameters)->query;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownAgeGroups(): iterable
    {
        yield 'pre-#1040 key' => ['0_18'];
        yield 'unknown bucket' => ['unknown'];
        yield 'other input' => ['foo'];
    }

    #[DataProvider('unknownAgeGroups')]
    public function testIgnoresUnknownAgeGroups(string $value): void
    {
        $filter = $this->factory->fromQuery($this->queryBag(['age_group' => $value]));

        self::assertNull($filter->ageGroup);
        self::assertFalse($filter->isActive());
    }

    /**
     * @return iterable<string, array{StatisticsDrawerFilter}>
     */
    public static function drawerFilters(): iterable
    {
        yield 'empty' => [new StatisticsDrawerFilter()];
        yield 'values' => [new StatisticsDrawerFilter(gender: 2, urgency: 1, ageGroup: 'over_65', department: 12, speciality: 34)];
        yield 'flags' => [new StatisticsDrawerFilter(requiresResus: true, isShock: false, isCpr: true, departmentWasClosed: false)];
        yield 'infection' => [new StatisticsDrawerFilter(isInfectious: true, infection: 7)];
        yield 'not infectious' => [new StatisticsDrawerFilter(isInfectious: false)];
    }

    /**
     * #1041: the monthly report links keep its filter, so the query written by the DTO must parse back to it.
     */
    #[DataProvider('drawerFilters')]
    public function testQueryParamsParseBackToTheSameFilter(StatisticsDrawerFilter $filter): void
    {
        $params = array_map(strval(...), $filter->toQueryParams());

        $parsed = $this->factory->fromQuery($this->queryBag($params));

        self::assertEquals($filter, $parsed);
    }

    /**
     * @return iterable<string, array{StatisticsDrawerFilter, array<string, int>}>
     */
    public static function infectionQueryParams(): iterable
    {
        yield 'not infectious' => [new StatisticsDrawerFilter(isInfectious: false), ['isInfectious' => 0]];
        yield 'a concrete infection leaves the flag out' => [new StatisticsDrawerFilter(isInfectious: true, infection: 7), ['infection' => 7]];
    }

    /**
     * @param array<string, int> $expected
     */
    #[DataProvider('infectionQueryParams')]
    public function testInfectionQueryParams(StatisticsDrawerFilter $filter, array $expected): void
    {
        $params = $filter->toQueryParams();

        self::assertSame($expected, $params);
    }

    public function testWithDepartmentWasClosedKeepsTheOtherFields(): void
    {
        $filter = new StatisticsDrawerFilter(urgency: 1, infection: 7, departmentWasClosed: false)->withDepartmentWasClosed(true);

        self::assertEquals(new StatisticsDrawerFilter(urgency: 1, infection: 7, departmentWasClosed: true), $filter);
    }
}
