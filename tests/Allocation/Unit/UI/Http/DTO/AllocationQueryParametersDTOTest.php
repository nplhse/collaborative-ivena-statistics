<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\UI\Http\DTO;

use App\Allocation\UI\Http\DTO\AllocationQueryParametersDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AllocationQueryParametersDTOTest extends TestCase
{
    public function testToListFilterCriteriaMapsAssignmentOccasionAndDepartmentWasClosed(): void
    {
        $dto = new AllocationQueryParametersDTO(
            assignment: 11,
            occasion: '22',
            departmentWasClosed: 1,
        );

        $criteria = $dto->toListFilterCriteria();

        self::assertSame(11, $criteria->assignment);
        self::assertSame('22', $criteria->occasion);
        self::assertSame(1, $criteria->departmentWasClosed);
    }

    public function testToListFilterCriteriaMapsCreatedAtRange(): void
    {
        $dto = new AllocationQueryParametersDTO(
            createdFrom: '2025-01-01',
            createdUntil: '2025-12-31',
        );

        $criteria = $dto->toListFilterCriteria();

        self::assertEquals(new \DateTimeImmutable('2025-01-01 00:00:00'), $criteria->createdFrom);
        self::assertEquals(new \DateTimeImmutable('2026-01-01 00:00:00'), $criteria->createdToExclusive);
        self::assertSame('2025-01-01', $dto->createdFromDate());
        self::assertSame('2025-12-31', $dto->createdUntilDate());
        self::assertTrue($dto->hasCreatedAtRange());
    }

    public function testToListFilterCriteriaMapsLegacyCreatedToExclusive(): void
    {
        $dto = new AllocationQueryParametersDTO(
            createdFrom: '2026-03-01T00:00:00',
            createdToExclusive: '2026-04-01T00:00:00',
        );

        $criteria = $dto->toListFilterCriteria();

        self::assertEquals(new \DateTimeImmutable('2026-03-01 00:00:00'), $criteria->createdFrom);
        self::assertEquals(new \DateTimeImmutable('2026-04-01 00:00:00'), $criteria->createdToExclusive);
        self::assertSame('2026-03-31', $dto->createdUntilDate());
    }

    public function testToListFilterCriteriaMapsOptionalRelationSentinels(): void
    {
        $dto = new AllocationQueryParametersDTO(
            secondaryIndication: 'none',
            secondaryTransport: 'none',
            occasion: 'none',
        );

        $criteria = $dto->toListFilterCriteria();

        self::assertSame('none', $criteria->secondaryTransport);
        self::assertSame('none', $criteria->occasion);
        self::assertSame('none', $criteria->secondaryIndication);
    }

    #[DataProvider('infectionProvider')]
    public function testToListFilterCriteriaResolvesTheInfectionFilter(?string $isInfectious, ?string $infection, ?int $expectedPresence, ?int $expectedId): void
    {
        $criteria = new AllocationQueryParametersDTO(isInfectious: $isInfectious, infection: $infection)->toListFilterCriteria();

        self::assertSame([$expectedPresence, $expectedId], [$criteria->isInfectious, $criteria->infection]);
    }

    /**
     * @return array<string, array{isInfectious: ?string, infection: ?string, expectedPresence: ?int, expectedId: ?int}>
     */
    public static function infectionProvider(): array
    {
        return [
            'not infectious' => ['isInfectious' => '0', 'infection' => null, 'expectedPresence' => 0, 'expectedId' => null],
            'infectious' => ['isInfectious' => '1', 'infection' => null, 'expectedPresence' => 1, 'expectedId' => null],
            'empty presence is no filter' => ['isInfectious' => '', 'infection' => null, 'expectedPresence' => null, 'expectedId' => null],
            'without infection' => ['isInfectious' => null, 'infection' => 'none', 'expectedPresence' => 0, 'expectedId' => null],
            'any infection' => ['isInfectious' => null, 'infection' => 'any', 'expectedPresence' => 1, 'expectedId' => null],
            'one infection' => ['isInfectious' => null, 'infection' => '9', 'expectedPresence' => 1, 'expectedId' => 9],
            'the infection select wins over the presence' => ['isInfectious' => '0', 'infection' => '9', 'expectedPresence' => 1, 'expectedId' => 9],
        ];
    }

    #[DataProvider('hospitalFilterProvider')]
    public function testResolvedHospitalFilterPrefersTheFilterOverTheLegacyScope(?string $hospitalFilter, ?string $hospitalScope, ?int $hospital, string $expected): void
    {
        $dto = new AllocationQueryParametersDTO(hospitalScope: $hospitalScope, hospital: $hospital, hospitalFilter: $hospitalFilter);

        self::assertSame($expected, $dto->resolvedHospitalFilter());
    }

    /**
     * @return array<string, array{hospitalFilter: ?string, hospitalScope: ?string, hospital: ?int, expected: string}>
     */
    public static function hospitalFilterProvider(): array
    {
        return [
            'nothing set' => ['hospitalFilter' => null, 'hospitalScope' => null, 'hospital' => null, 'expected' => ''],
            'an empty legacy scope is no scope' => ['hospitalFilter' => null, 'hospitalScope' => '', 'hospital' => 7, 'expected' => ''],
            'the filter as given' => ['hospitalFilter' => '12', 'hospitalScope' => null, 'hospital' => null, 'expected' => '12'],
            'the filter wins over the legacy scope' => ['hospitalFilter' => 'my_hospitals', 'hospitalScope' => 'my_hospitals', 'hospital' => 7, 'expected' => 'my_hospitals'],
            'legacy scope with one hospital' => ['hospitalFilter' => null, 'hospitalScope' => 'my_hospitals', 'hospital' => 7, 'expected' => '7'],
            'legacy scope without a hospital' => ['hospitalFilter' => null, 'hospitalScope' => 'my_hospitals', 'hospital' => null, 'expected' => 'my_hospitals'],
            'an empty filter falls back to the legacy scope' => ['hospitalFilter' => '', 'hospitalScope' => 'my_hospitals', 'hospital' => null, 'expected' => 'my_hospitals'],
        ];
    }

    #[DataProvider('activeFilterProvider')]
    public function testActiveFilterCountCountsEveryFilterWithAValue(AllocationQueryParametersDTO $query, int $expected): void
    {
        self::assertSame($expected, $query->activeFilterCount());
    }

    /**
     * @return array<string, array{query: AllocationQueryParametersDTO, expected: int}>
     */
    public static function activeFilterProvider(): array
    {
        return [
            'no filter' => ['query' => new AllocationQueryParametersDTO(), 'expected' => 0],
            'sorting, paging and the page size are no filters' => ['query' => new AllocationQueryParametersDTO(page: 2, limit: 25, cursor: 'abc', orderBy: 'asc', sortBy: 'age'), 'expected' => 0],
            'empty values from the form are no filters' => ['query' => new AllocationQueryParametersDTO(tier: '', urgency: '', secondaryTransport: '', closureAtAssignment: '', hospitalScope: ''), 'expected' => 0],
            'one filter' => ['query' => new AllocationQueryParametersDTO(urgency: '1'), 'expected' => 1],
            'the import alone' => ['query' => new AllocationQueryParametersDTO(importId: 12), 'expected' => 1],
            'a "no" counts like a "yes"' => ['query' => new AllocationQueryParametersDTO(requiresResus: 0, isInfectious: '0'), 'expected' => 2],
            'the created-at range counts once' => ['query' => new AllocationQueryParametersDTO(createdFrom: '2025-01-01', createdUntil: '2025-12-31'), 'expected' => 1],
            'the hospital filter' => ['query' => new AllocationQueryParametersDTO(hospitalFilter: 'my_hospitals'), 'expected' => 1],
            'the legacy hospital scope' => ['query' => new AllocationQueryParametersDTO(hospitalScope: 'my_hospitals', hospital: 7), 'expected' => 1],
            'every filter' => ['query' => new AllocationQueryParametersDTO(
                importId: 12,
                tier: 'Full',
                location: 'Urban',
                size: 'Large',
                urgency: '1',
                dispatchArea: 1,
                state: 2,
                requiresResus: 1,
                requiresCathlab: 1,
                indication: 101,
                secondaryIndication: 'none',
                secondaryTransport: 'any',
                isVentilated: 1,
                isShock: 1,
                isCPR: 1,
                isPregnant: 1,
                isWorkAccident: 1,
                isInfectious: '1',
                infection: '3',
                department: 4,
                speciality: 5,
                assignment: 6,
                occasion: 'none',
                departmentWasClosed: 1,
                closureAtAssignment: 'closed',
                transportType: 'G',
                hospitalFilter: '9',
                createdFrom: '2025-01-01',
            ), 'expected' => 28],
        ];
    }
}
