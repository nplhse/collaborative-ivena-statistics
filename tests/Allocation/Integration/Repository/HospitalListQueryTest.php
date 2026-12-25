<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Repository;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AddressFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Allocation\UI\Http\DTO\HospitalQueryParametersDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Sorting and filters of the hospital list (#1348). `lastChange` is covered by HospitalAndIndicationListLastChangeSortTest.
 *
 * Fixture, created in this order; every sort key orders it differently from the name:
 *
 * |                     | Alpha       | Bravo       | Charlie     |
 * |---------------------|-------------|-------------|-------------|
 * | dispatch area       | Zeta Area   | Alpha Area  | Mid Area    |
 * | state               | Bayern      | Hessen      | Berlin      |
 * | location            | Rural       | Urban       | Mixed       |
 * | tier                | Extended    | Basic       | Full        |
 * | size                | Small       | Large       | Medium      |
 * | beds                | 450         | 1100        | 120         |
 * | postal code, city   | 60311 Frankfurt | 34117 Kassel | 35390 Gießen |
 * | participating since | 2024-01-01  | –           | 2023-03-01  |
 *
 * Alpha and Charlie take part in the study, Bravo does not. PostgreSQL sorts the missing date last when ascending.
 */
#[ResetDatabase]
final class HospitalListQueryTest extends KernelTestCase
{
    /** @var array<string, list<string>> ascending order per sort key; descending is the reverse */
    private const array ASCENDING = [
        'name' => ['Alpha', 'Bravo', 'Charlie'],
        'dispatchArea' => ['Bravo', 'Charlie', 'Alpha'],
        'state' => ['Alpha', 'Charlie', 'Bravo'],
        'location' => ['Alpha', 'Charlie', 'Bravo'],
        'tier' => ['Bravo', 'Alpha', 'Charlie'],
        'size' => ['Alpha', 'Charlie', 'Bravo'],
        'beds' => ['Charlie', 'Alpha', 'Bravo'],
        'postalCode' => ['Bravo', 'Charlie', 'Alpha'],
        'city' => ['Alpha', 'Charlie', 'Bravo'],
        'participatingSince' => ['Charlie', 'Alpha', 'Bravo'],
    ];

    /** @var array<string, int> */
    private array $references = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
    }

    /**
     * One seed for all keys; the descending case puts the missing date of Bravo first, the reverse of ascending (#2817).
     */
    public function testEverySortKeyOrdersTheList(): void
    {
        $this->seed();

        foreach (self::ASCENDING as $sortBy => $ascending) {
            self::assertSame($ascending, $this->names(new HospitalQueryParametersDTO(orderBy: 'asc', sortBy: $sortBy)), $sortBy);
        }
        self::assertSame(['Bravo', 'Alpha', 'Charlie'], $this->names(new HospitalQueryParametersDTO(orderBy: 'desc', sortBy: 'participatingSince')));
    }

    public function testHospitalsOfOneSizeAreOrderedByBeds(): void
    {
        $state = StateFactory::createOne(['name' => 'Hessen']);
        $area = DispatchAreaFactory::createOne(['name' => 'Frankfurt', 'state' => $state]);
        foreach (['Large 900' => [HospitalSize::LARGE, 900], 'Large 1200' => [HospitalSize::LARGE, 1200], 'Large 700' => [HospitalSize::LARGE, 700], 'Small' => [HospitalSize::SMALL, 200]] as $name => [$size, $beds]) {
            HospitalFactory::createOne(['name' => $name, 'size' => $size, 'beds' => $beds, 'state' => $state, 'dispatchArea' => $area]);
        }

        self::assertSame(['Large 1200', 'Large 900', 'Large 700', 'Small'], $this->names(new HospitalQueryParametersDTO(orderBy: 'desc', sortBy: 'size')));
    }

    /**
     * Equal sort values fall back to the id in the same direction, so pages of equal rows stay disjoint.
     *
     * @param list<string> $expected
     */
    #[DataProvider('tieBreakerProvider')]
    public function testEqualSortValuesAreOrderedById(string $orderBy, array $expected): void
    {
        $state = StateFactory::createOne(['name' => 'Hessen']);
        $area = DispatchAreaFactory::createOne(['name' => 'Frankfurt', 'state' => $state]);
        foreach (['First', 'Second', 'Third'] as $name) {
            HospitalFactory::createOne(['name' => $name, 'tier' => HospitalTier::FULL, 'state' => $state, 'dispatchArea' => $area]);
        }

        self::assertSame($expected, $this->names(new HospitalQueryParametersDTO(orderBy: $orderBy, sortBy: 'tier')));
    }

    /**
     * @return array<string, array{orderBy: string, expected: list<string>}>
     */
    public static function tieBreakerProvider(): array
    {
        return [
            'ascending' => ['orderBy' => 'asc', 'expected' => ['First', 'Second', 'Third']],
            'descending' => ['orderBy' => 'desc', 'expected' => ['Third', 'Second', 'First']],
        ];
    }

    /**
     * @param \Closure(array<string, int>): HospitalQueryParametersDTO $query
     * @param list<string>                                             $expected
     */
    #[DataProvider('filterProvider')]
    public function testAFilterKeepsOnlyTheMatchingHospitals(\Closure $query, array $expected): void
    {
        $this->seed();

        self::assertSame($expected, $this->names($query($this->references)));
    }

    /**
     * @return array<string, array{query: \Closure(array<string, int>): HospitalQueryParametersDTO, expected: list<string>}>
     */
    public static function filterProvider(): array
    {
        return [
            'tier' => ['query' => static fn (array $ref): HospitalQueryParametersDTO => new HospitalQueryParametersDTO(tier: HospitalTier::FULL->value), 'expected' => ['Charlie']],
            'location' => ['query' => static fn (array $ref): HospitalQueryParametersDTO => new HospitalQueryParametersDTO(location: HospitalLocation::URBAN->value), 'expected' => ['Bravo']],
            'size' => ['query' => static fn (array $ref): HospitalQueryParametersDTO => new HospitalQueryParametersDTO(size: HospitalSize::SMALL->value), 'expected' => ['Alpha']],
            'empty values from the form are no filters' => ['query' => static fn (array $ref): HospitalQueryParametersDTO => new HospitalQueryParametersDTO(tier: '', location: '', size: '', participating: ''), 'expected' => ['Alpha', 'Bravo', 'Charlie']],
            'state' => ['query' => static fn (array $ref): HospitalQueryParametersDTO => new HospitalQueryParametersDTO(state: $ref['Hessen']), 'expected' => ['Bravo']],
            'dispatch area' => ['query' => static fn (array $ref): HospitalQueryParametersDTO => new HospitalQueryParametersDTO(dispatchArea: $ref['Mid Area']), 'expected' => ['Charlie']],
            'participating' => ['query' => static fn (array $ref): HospitalQueryParametersDTO => new HospitalQueryParametersDTO(participating: '1'), 'expected' => ['Alpha', 'Charlie']],
            'not participating' => ['query' => static fn (array $ref): HospitalQueryParametersDTO => new HospitalQueryParametersDTO(participating: '0'), 'expected' => ['Bravo']],
            'search in the name' => ['query' => static fn (array $ref): HospitalQueryParametersDTO => new HospitalQueryParametersDTO(search: 'rav'), 'expected' => ['Bravo']],
        ];
    }

    /**
     * @return list<string>
     */
    private function names(HospitalQueryParametersDTO $query): array
    {
        /** @var list<Hospital> $hospitals */
        $hospitals = self::getContainer()->get(HospitalRepository::class)->hospitalListQuery($query)->getQuery()->getResult();

        return array_map(static fn (Hospital $hospital): string => (string) $hospital->getName(), $hospitals);
    }

    private function seed(): void
    {
        $bayern = StateFactory::createOne(['name' => 'Bayern']);
        $hessen = StateFactory::createOne(['name' => 'Hessen']);
        $berlin = StateFactory::createOne(['name' => 'Berlin']);
        $zeta = DispatchAreaFactory::createOne(['name' => 'Zeta Area', 'state' => $bayern]);
        $alpha = DispatchAreaFactory::createOne(['name' => 'Alpha Area', 'state' => $hessen]);
        $mid = DispatchAreaFactory::createOne(['name' => 'Mid Area', 'state' => $berlin]);
        $this->references = ['Hessen' => (int) $hessen->getId(), 'Mid Area' => (int) $mid->getId()];

        $hospitals = [
            'Alpha' => [$bayern, $zeta, HospitalLocation::RURAL, HospitalTier::EXTENDED, HospitalSize::SMALL, 450, '60311', 'Frankfurt', true, '2024-01-01'],
            'Bravo' => [$hessen, $alpha, HospitalLocation::URBAN, HospitalTier::BASIC, HospitalSize::LARGE, 1100, '34117', 'Kassel', false, null],
            'Charlie' => [$berlin, $mid, HospitalLocation::MIXED, HospitalTier::FULL, HospitalSize::MEDIUM, 120, '35390', 'Gießen', true, '2023-03-01'],
        ];
        foreach ($hospitals as $name => [$state, $area, $location, $tier, $size, $beds, $postalCode, $city, $participating, $since]) {
            HospitalFactory::createOne([
                'name' => $name,
                'state' => $state,
                'dispatchArea' => $area,
                'location' => $location,
                'tier' => $tier,
                'size' => $size,
                'beds' => $beds,
                'address' => AddressFactory::new(['street' => 'Main Street 1', 'postalCode' => $postalCode, 'city' => $city, 'state' => '', 'country' => 'DE'])->create(),
                'isParticipating' => $participating,
                'participatingSince' => null === $since ? null : new \DateTimeImmutable($since),
            ]);
        }
    }
}
