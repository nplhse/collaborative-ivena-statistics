<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Query;

use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SecondaryTransportFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Query\ListAllocationsQuery;
use App\Allocation\UI\Http\DTO\AllocationQueryParametersDTO;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The filters of the allocation list, from the query parameters to the rows (#1348).
 *
 * Fixture, one allocation per column; every flag not listed is false, every relation not listed is empty:
 *
 * |                      | A                       | B                    | C                    | D                    |
 * |----------------------|-------------------------|----------------------|----------------------|----------------------|
 * | hospital (import)    | North (North import)    | North (North import) | South (South import) | South (South import) |
 * | urgency              | emergency               | inpatient            | inpatient            | outpatient           |
 * | flags                | resus, cathlab, ventil. | shock, CPR           | pregnant             | work accident        |
 * | indication (code)    | 101                     | 202                  | 101                  | 202                  |
 * | secondary indication | –                       | Sepsis               | –                    | –                    |
 * | secondary transport  | Helicopter              | Ambulance            | –                    | –                    |
 * | infection            | –                       | –                    | Covid                | MRSA                 |
 * | department           | Cardiology              | Neurology            | Cardiology           | Neurology            |
 * | speciality           | Internal                | Neuro                | Internal             | Neuro                |
 * | assignment           | Rescue                  | Physician            | Rescue               | Physician            |
 * | occasion             | Fall                    | –                    | Fall                 | –                    |
 * | department closed    | yes                     | no                   | no                   | no                   |
 * | transport type       | ground                  | air                  | ground               | ground               |
 * | created at           | 2026-02-28 23:59        | 2026-03-01 00:00     | 2026-03-31 23:59     | 2026-04-01 00:00     |
 *
 * North: Full tier, urban, large, in Hessen / Frankfurt. South: Basic tier, rural, small, in Bayern / München.
 * The fixture is created once for the class (#2817).
 */
#[ShareSetUpBeforeClassChanges]
final class ListAllocationsQueryFiltersTest extends KernelTestCase
{
    use CreatesDataForTheClass;

    private static int $administratorId = 0;

    /** @var array<int, string> allocation id => label */
    private static array $labels = [];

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
     * @param \Closure(array<string, int>): AllocationQueryParametersDTO $query
     * @param list<string>                                               $expected
     */
    #[DataProvider('filterProvider')]
    public function testAFilterKeepsOnlyTheMatchingAllocations(\Closure $query, array $expected): void
    {
        $administrator = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, self::$administratorId);
        self::assertInstanceOf(User::class, $administrator);

        $rows = self::getContainer()->get(ListAllocationsQuery::class)
            ->getPaginator($query(self::$references), $administrator)
            ->getItems();

        $labels = array_map(static fn (array $row): string => self::$labels[(int) $row['id']], $rows);
        sort($labels);
        self::assertSame($expected, $labels);
    }

    /**
     * @return array<string, array{query: \Closure(array<string, int>): AllocationQueryParametersDTO, expected: list<string>}>
     */
    public static function filterProvider(): array
    {
        return [
            'no filter' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(), 'expected' => ['A', 'B', 'C', 'D']],
            'import' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(importId: $ref['North import']), 'expected' => ['A', 'B']],
            'hospital tier' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(tier: HospitalTier::FULL->value), 'expected' => ['A', 'B']],
            'hospital location' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(location: HospitalLocation::RURAL->value), 'expected' => ['C', 'D']],
            'hospital size' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(size: HospitalSize::LARGE->value), 'expected' => ['A', 'B']],
            'state' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(state: $ref['Bayern']), 'expected' => ['C', 'D']],
            'dispatch area' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(dispatchArea: $ref['Frankfurt']), 'expected' => ['A', 'B']],
            'urgency' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(urgency: (string) AllocationUrgency::INPATIENT->value), 'expected' => ['B', 'C']],
            'an unknown urgency is no filter' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(urgency: 'not-a-urgency'), 'expected' => ['A', 'B', 'C', 'D']],
            'requires resus' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(requiresResus: 1), 'expected' => ['A']],
            'does not require resus' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(requiresResus: 0), 'expected' => ['B', 'C', 'D']],
            'requires cathlab' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(requiresCathlab: 1), 'expected' => ['A']],
            'ventilated' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(isVentilated: 1), 'expected' => ['A']],
            'shock' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(isShock: 1), 'expected' => ['B']],
            'CPR' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(isCPR: 1), 'expected' => ['B']],
            'pregnant' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(isPregnant: 1), 'expected' => ['C']],
            'work accident' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(isWorkAccident: 1), 'expected' => ['D']],
            'not a work accident' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(isWorkAccident: 0), 'expected' => ['A', 'B', 'C']],
            'indication by code' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(indication: 101), 'expected' => ['A', 'C']],
            'without secondary indication' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(secondaryIndication: 'none'), 'expected' => ['A', 'C', 'D']],
            'one secondary indication' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(secondaryIndication: (string) $ref['Sepsis']), 'expected' => ['B']],
            'any secondary indication is no filter' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(secondaryIndication: 'any'), 'expected' => ['A', 'B', 'C', 'D']],
            'without secondary transport' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(secondaryTransport: 'none'), 'expected' => ['C', 'D']],
            'any secondary transport' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(secondaryTransport: 'any'), 'expected' => ['A', 'B']],
            'one secondary transport' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(secondaryTransport: (string) $ref['Helicopter']), 'expected' => ['A']],
            'not infectious' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(isInfectious: '0'), 'expected' => ['A', 'B']],
            'infectious' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(isInfectious: '1'), 'expected' => ['C', 'D']],
            'without infection' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(infection: 'none'), 'expected' => ['A', 'B']],
            'any infection' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(infection: 'any'), 'expected' => ['C', 'D']],
            'one infection' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(infection: (string) $ref['Covid']), 'expected' => ['C']],
            'one infection wins over not infectious' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(isInfectious: '0', infection: (string) $ref['Covid']), 'expected' => ['C']],
            'department' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(department: $ref['Cardiology']), 'expected' => ['A', 'C']],
            'speciality' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(speciality: $ref['Neuro']), 'expected' => ['B', 'D']],
            'assignment' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(assignment: $ref['Physician']), 'expected' => ['B', 'D']],
            'without occasion' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(occasion: 'none'), 'expected' => ['B', 'D']],
            'any occasion is no filter' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(occasion: 'any'), 'expected' => ['A', 'B', 'C', 'D']],
            'one occasion' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(occasion: (string) $ref['Fall']), 'expected' => ['A', 'C']],
            'department was closed' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(departmentWasClosed: 1), 'expected' => ['A']],
            'department was open' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(departmentWasClosed: 0), 'expected' => ['B', 'C', 'D']],
            'transport type' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(transportType: AllocationTransportType::AIR->value), 'expected' => ['B']],
            'created in March, both days included' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(createdFrom: '2026-03-01', createdUntil: '2026-03-31'), 'expected' => ['B', 'C']],
            'created in March, legacy exclusive end' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(createdFrom: '2026-03-01T00:00:00', createdToExclusive: '2026-04-01T00:00:00'), 'expected' => ['B', 'C']],
            'filters combine with AND' => ['query' => static fn (array $ref): AllocationQueryParametersDTO => new AllocationQueryParametersDTO(tier: HospitalTier::FULL->value, urgency: (string) AllocationUrgency::INPATIENT->value), 'expected' => ['B']],
        ];
    }

    private static function seed(): void
    {
        $administrator = UserFactory::createOne(['username' => 'list-filter-admin', 'roles' => ['ROLE_USER', 'ROLE_ADMIN']]);
        self::$administratorId = (int) $administrator->getId();
        $hessen = StateFactory::createOne(['name' => 'Hessen']);
        $bayern = StateFactory::createOne(['name' => 'Bayern']);
        $frankfurt = DispatchAreaFactory::createOne(['name' => 'Frankfurt', 'state' => $hessen]);
        $muenchen = DispatchAreaFactory::createOne(['name' => 'München', 'state' => $bayern]);
        $north = HospitalFactory::createOne(['name' => 'North', 'owner' => null, 'state' => $hessen, 'dispatchArea' => $frankfurt, 'tier' => HospitalTier::FULL, 'location' => HospitalLocation::URBAN, 'size' => HospitalSize::LARGE]);
        $south = HospitalFactory::createOne(['name' => 'South', 'owner' => null, 'state' => $bayern, 'dispatchArea' => $muenchen, 'tier' => HospitalTier::BASIC, 'location' => HospitalLocation::RURAL, 'size' => HospitalSize::SMALL]);
        $northImport = ImportFactory::createOne(['name' => 'North import', 'hospital' => $north, 'createdBy' => $administrator]);
        $southImport = ImportFactory::createOne(['name' => 'South import', 'hospital' => $south, 'createdBy' => $administrator]);
        $cardiology = DepartmentFactory::createOne(['name' => 'Cardiology']);
        $neurology = DepartmentFactory::createOne(['name' => 'Neurology']);
        $internal = SpecialityFactory::createOne(['name' => 'Internal']);
        $neuro = SpecialityFactory::createOne(['name' => 'Neuro']);
        $rescue = AssignmentFactory::createOne(['name' => 'Rescue']);
        $physician = AssignmentFactory::createOne(['name' => 'Physician']);
        $fall = OccasionFactory::createOne(['name' => 'Fall']);
        $helicopter = SecondaryTransportFactory::createOne(['name' => 'Helicopter']);
        $ambulance = SecondaryTransportFactory::createOne(['name' => 'Ambulance']);
        $covid = InfectionFactory::createOne(['name' => 'Covid']);
        $mrsa = InfectionFactory::createOne(['name' => 'MRSA']);
        $chestPain = IndicationNormalizedFactory::createOne(['name' => 'Chest pain', 'code' => 101]);
        $stroke = IndicationNormalizedFactory::createOne(['name' => 'Stroke', 'code' => 202]);
        $sepsis = IndicationNormalizedFactory::createOne(['name' => 'Sepsis', 'code' => 303]);
        $raw = IndicationRawFactory::createOne(['name' => 'Raw indication']);

        self::$references = [
            'North import' => (int) $northImport->getId(),
            'Bayern' => (int) $bayern->getId(),
            'Frankfurt' => (int) $frankfurt->getId(),
            'Sepsis' => (int) $sepsis->getId(),
            'Helicopter' => (int) $helicopter->getId(),
            'Covid' => (int) $covid->getId(),
            'Cardiology' => (int) $cardiology->getId(),
            'Neuro' => (int) $neuro->getId(),
            'Physician' => (int) $physician->getId(),
            'Fall' => (int) $fall->getId(),
        ];

        $north = ['hospital' => $north, 'import' => $northImport, 'state' => $hessen, 'dispatchArea' => $frankfurt];
        $south = ['hospital' => $south, 'import' => $southImport, 'state' => $bayern, 'dispatchArea' => $muenchen];
        $none = [
            'requiresResus' => false, 'requiresCathlab' => false, 'isVentilated' => false, 'isShock' => false, 'isCPR' => false,
            'isPregnant' => false, 'isWorkAccident' => false, 'departmentWasClosed' => false,
            'indicationRaw' => $raw, 'secondaryIndicationNormalized' => null, 'secondaryTransport' => null, 'infection' => null, 'occasion' => null,
            'transportType' => AllocationTransportType::GROUND, 'assessment' => null,
        ];
        $allocations = [
            'A' => [...$north, 'urgency' => AllocationUrgency::EMERGENCY, 'requiresResus' => true, 'requiresCathlab' => true, 'isVentilated' => true, 'indicationNormalized' => $chestPain, 'secondaryTransport' => $helicopter, 'department' => $cardiology, 'speciality' => $internal, 'assignment' => $rescue, 'occasion' => $fall, 'departmentWasClosed' => true, 'createdAt' => new \DateTimeImmutable('2026-02-28 23:59:00')],
            'B' => [...$north, 'urgency' => AllocationUrgency::INPATIENT, 'isShock' => true, 'isCPR' => true, 'indicationNormalized' => $stroke, 'secondaryIndicationNormalized' => $sepsis, 'secondaryTransport' => $ambulance, 'department' => $neurology, 'speciality' => $neuro, 'assignment' => $physician, 'transportType' => AllocationTransportType::AIR, 'createdAt' => new \DateTimeImmutable('2026-03-01 00:00:00')],
            'C' => [...$south, 'urgency' => AllocationUrgency::INPATIENT, 'isPregnant' => true, 'indicationNormalized' => $chestPain, 'infection' => $covid, 'department' => $cardiology, 'speciality' => $internal, 'assignment' => $rescue, 'occasion' => $fall, 'createdAt' => new \DateTimeImmutable('2026-03-31 23:59:00')],
            'D' => [...$south, 'urgency' => AllocationUrgency::OUTPATIENT, 'isWorkAccident' => true, 'indicationNormalized' => $stroke, 'infection' => $mrsa, 'department' => $neurology, 'speciality' => $neuro, 'assignment' => $physician, 'createdAt' => new \DateTimeImmutable('2026-04-01 00:00:00')],
        ];
        foreach ($allocations as $label => $attributes) {
            self::$labels[(int) AllocationFactory::createOne([...$none, ...$attributes])->getId()] = $label;
        }
    }
}
