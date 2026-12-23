<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Repository;

use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\MciCaseFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Repository\MciCaseRepository;
use App\Allocation\UI\Http\DTO\MciCaseQueryParametersDTO;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Pagination\PaginatesQueries;
use App\User\Domain\Factory\UserFactory;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The filters of the MCI case list (#1348). Fixture, one case per column; flags not listed are false:
 *
 * |                       | A                     | B                     | C                  |
 * |-----------------------|-----------------------|-----------------------|--------------------|
 * | MCI id                | MANV-2024-shared-42   | MANV-2024-shared-42   | MANV-2024-other-7  |
 * | title                 | Bridge collapse west  | Bridge collapse east  | Unrelated incident |
 * | hospital (import)     | Alpha (Alpha import)  | Beta (Beta import)    | Gamma (Gamma imp.) |
 * | state / dispatch area | Hessen / Frankfurt    | Hessen / Offenbach    | Bayern / München   |
 * | urgency               | emergency             | inpatient             | outpatient         |
 * | transport type        | ground                | air                   | air                |
 * | department/speciality | Cardiology / Internal | –                     | –                  |
 * | department closed     | yes                   | no                    | no                 |
 * | flags                 | resus, physician      | –                     | –                  |
 * | indication (code)     | 4242                  | –                     | –                  |
 * | occasion              | Fall                  | –                     | –                  |
 * | infection             | Covid                 | –                     | –                  |
 * | arrival at            | 2024-01-15            | 2024-03-01            | 2024-06-01         |
 */
#[ShareSetUpBeforeClassChanges]
final class MciCaseListFilterTest extends DatabaseKernelTestCase
{
    use CreatesDataForTheClass;
    use PaginatesQueries;

    /** @var array<string, int> */
    private static array $references = [];

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::createDataForTheClass(static function (): void {
            self::seed();
        });
    }

    /**
     * @param \Closure(array<string, int>): MciCaseQueryParametersDTO $query
     * @param list<string>                                            $expected
     */
    #[DataProvider('filterProvider')]
    public function testAFilterKeepsOnlyTheMatchingCases(\Closure $query, array $expected): void
    {
        $rows = $this->paginateQuery(self::getContainer()->get(MciCaseRepository::class)->listQuery($query(self::$references)))->getItems();

        /** @var list<array{mciTitle: string}> $rows */
        $titles = array_map(static fn (array $row): string => substr($row['mciTitle'], 0, 1), $rows);
        sort($titles);
        self::assertSame($expected, $titles);
    }

    /**
     * Each title starts with its case letter, so the test compares the first letters of the titles.
     *
     * @return array<string, array{query: \Closure(array<string, int>): MciCaseQueryParametersDTO, expected: list<string>}>
     */
    public static function filterProvider(): array
    {
        return [
            'no filter' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(), 'expected' => ['A', 'B', 'C']],
            'MCI id across hospitals' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(mciId: 'MANV-2024-shared-42'), 'expected' => ['A', 'B']],
            'a blank MCI id and search are no filter' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(mciId: '  ', search: ''), 'expected' => ['A', 'B', 'C']],
            'search in the MCI id' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(search: 'shared-42'), 'expected' => ['A', 'B']],
            'search in the title, ignoring case' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(search: 'Collapse WEST'), 'expected' => ['A']],
            'import' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(importId: $ref['Alpha import']), 'expected' => ['A']],
            'hospital' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(hospital: $ref['Beta']), 'expected' => ['B']],
            'state' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(state: $ref['Hessen']), 'expected' => ['A', 'B']],
            'dispatch area' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(dispatchArea: $ref['München']), 'expected' => ['C']],
            'arrival range, both days included' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(arrivalFrom: '2024-01-15', arrivalUntil: '2024-03-01'), 'expected' => ['A', 'B']],
            'urgency' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(urgency: (string) AllocationUrgency::EMERGENCY->value), 'expected' => ['A']],
            'an unknown urgency is no filter' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(urgency: 'not-a-urgency'), 'expected' => ['A', 'B', 'C']],
            'transport type' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(transportType: AllocationTransportType::AIR->value), 'expected' => ['B', 'C']],
            'department' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(department: $ref['Cardiology']), 'expected' => ['A']],
            'speciality' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(speciality: $ref['Internal']), 'expected' => ['A']],
            'department was closed' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(departmentWasClosed: 1), 'expected' => ['A']],
            'requires resus' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(requiresResus: 1), 'expected' => ['A']],
            'with physician' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(isWithPhysician: 1), 'expected' => ['A']],
            'indication by code' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(indication: 4242), 'expected' => ['A']],
            'one occasion' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(occasion: (string) $ref['Fall']), 'expected' => ['A']],
            'without occasion' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(occasion: 'none'), 'expected' => ['B', 'C']],
            'one infection' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(infection: (string) $ref['Covid']), 'expected' => ['A']],
            'any infection' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(infection: 'any'), 'expected' => ['A']],
            'without infection' => ['query' => static fn (array $ref): MciCaseQueryParametersDTO => new MciCaseQueryParametersDTO(infection: 'none'), 'expected' => ['B', 'C']],
        ];
    }

    private static function seed(): void
    {
        $user = UserFactory::createOne(['username' => 'mci-filter-user']);
        $hessen = StateFactory::createOne(['name' => 'Hessen']);
        $bayern = StateFactory::createOne(['name' => 'Bayern']);
        $areas = [
            'A' => DispatchAreaFactory::createOne(['name' => 'Frankfurt', 'state' => $hessen]),
            'B' => DispatchAreaFactory::createOne(['name' => 'Offenbach', 'state' => $hessen]),
            'C' => DispatchAreaFactory::createOne(['name' => 'München', 'state' => $bayern]),
        ];
        $hospitals = [];
        $imports = [];
        foreach (['A' => 'Alpha', 'B' => 'Beta', 'C' => 'Gamma'] as $case => $name) {
            $hospitals[$case] = HospitalFactory::createOne(['name' => $name, 'owner' => $user, 'createdBy' => $user, 'state' => $areas[$case]->getState(), 'dispatchArea' => $areas[$case]]);
            $imports[$case] = ImportFactory::createOne(['name' => $name.' import', 'hospital' => $hospitals[$case], 'createdBy' => $user]);
        }
        $cardiology = DepartmentFactory::createOne(['name' => 'Cardiology', 'createdBy' => $user]);
        $internal = SpecialityFactory::createOne(['name' => 'Internal', 'createdBy' => $user]);
        $fall = OccasionFactory::createOne(['name' => 'Fall', 'createdBy' => $user]);
        $covid = InfectionFactory::createOne(['name' => 'Covid']);
        $indication = IndicationNormalizedFactory::createOne(['code' => 4242, 'createdBy' => $user]);

        self::$references = [
            'Alpha import' => (int) $imports['A']->getId(),
            'Beta' => (int) $hospitals['B']->getId(),
            'Hessen' => (int) $hessen->getId(),
            'München' => (int) $areas['C']->getId(),
            'Cardiology' => (int) $cardiology->getId(),
            'Internal' => (int) $internal->getId(),
            'Fall' => (int) $fall->getId(),
            'Covid' => (int) $covid->getId(),
        ];

        $none = [
            'department' => null, 'speciality' => null, 'departmentWasClosed' => false, 'requiresResus' => false, 'isWithPhysician' => false,
            'indicationNormalized' => null, 'indicationRaw' => null, 'occasion' => null, 'infection' => null,
        ];
        $cases = [
            'A' => ['mciId' => 'MANV-2024-shared-42', 'mciTitle' => 'A Bridge collapse west', 'urgency' => AllocationUrgency::EMERGENCY, 'transportType' => AllocationTransportType::GROUND, 'department' => $cardiology, 'speciality' => $internal, 'departmentWasClosed' => true, 'requiresResus' => true, 'isWithPhysician' => true, 'indicationNormalized' => $indication, 'occasion' => $fall, 'infection' => $covid, 'arrivalAt' => new \DateTimeImmutable('2024-01-15 08:00:00')],
            'B' => ['mciId' => 'MANV-2024-shared-42', 'mciTitle' => 'B Bridge collapse east', 'urgency' => AllocationUrgency::INPATIENT, 'transportType' => AllocationTransportType::AIR, 'arrivalAt' => new \DateTimeImmutable('2024-03-01 23:00:00')],
            'C' => ['mciId' => 'MANV-2024-other-7', 'mciTitle' => 'C Unrelated incident', 'urgency' => AllocationUrgency::OUTPATIENT, 'transportType' => AllocationTransportType::AIR, 'arrivalAt' => new \DateTimeImmutable('2024-06-01 08:00:00')],
        ];
        foreach ($cases as $case => $attributes) {
            MciCaseFactory::createOne([
                ...$none,
                'state' => $areas[$case]->getState(),
                'dispatchArea' => $areas[$case],
                'hospital' => $hospitals[$case],
                'import' => $imports[$case],
                ...$attributes,
            ]);
        }
    }
}
