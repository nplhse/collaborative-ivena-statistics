<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Query;

use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionBackfill;
use App\Allocation\Domain\Entity\Vehicle;
use App\Allocation\Domain\Enum\VehicleType;
use App\Allocation\Infrastructure\Query\ListAllocationsQuery;
use App\Allocation\UI\Http\DTO\AllocationQueryParametersDTO;
use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Hand-checkable fixture for the vehicle filter of the allocation list (ADR 054), invented free texts only:
 * - a1 'MTK 3-83-1' confirmed as RTW
 * - a2 'MTK 3-82-1' confirmed as NEF
 * - a3 'MTK 3-82-9' an alias of 3-82-1, so it counts as a confirmed NEF
 * - a4 'MTK 3-83-5' still open
 * - a5 'MTK 3-83-6' rejected
 * - a6 no vehicle
 *
 * Expected: any → a1, a2, a3; RTW → a1; NEF → a2, a3; ITW → none; an unknown value filters nothing.
 */
#[ResetDatabase]
final class VehicleFilterTest extends KernelTestCase
{
    use Factories;
    use FreeTextAllocationFixture;

    /** @var array<string, int> allocation id by fixture name */
    private array $ids = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->createFreeTextBase();

        $notes = ['a1' => 'MTK 3-83-1', 'a2' => 'MTK 3-82-1', 'a3' => 'MTK 3-82-9', 'a4' => 'MTK 3-83-5', 'a5' => 'MTK 3-83-6', 'a6' => 'ohne Angabe'];
        foreach ($notes as $text) {
            $this->allocationWithNotes($text);
        }
        self::getContainer()->get(FreeTextExtractionBackfill::class)->run(100);

        $byNotes = array_flip($notes);
        foreach ($this->connection()->fetchAllAssociative('SELECT id, notes FROM allocation') as $row) {
            $this->ids[$byNotes[(string) $row['notes']]] = (int) $row['id'];
        }

        $now = new \DateTimeImmutable('2026-12-16 12:00');
        $this->vehicle('3-83-1')->confirm(VehicleType::RTW, null, $now);
        $this->vehicle('3-82-1')->confirm(VehicleType::NEF, null, $now);
        $this->vehicle('3-82-9')->linkAsAliasOf($this->vehicle('3-82-1'), $now);
        $this->vehicle('3-83-6')->reject($now);
        $this->entityManager()->flush();
    }

    public function testAnyConfirmedVehicle(): void
    {
        self::assertSame(['a1', 'a2', 'a3'], $this->filtered('any'));
    }

    public function testOneVehicleTypeCountsAliasesWithTheirCanonicalSpelling(): void
    {
        self::assertSame(['a1'], $this->filtered('rtw'));
        self::assertSame(['a2', 'a3'], $this->filtered('nef'));
        self::assertSame([], $this->filtered('itw'));
    }

    public function testAnUnknownValueFiltersNothing(): void
    {
        $all = ['a1', 'a2', 'a3', 'a4', 'a5', 'a6'];
        self::assertSame($all, $this->filtered('bogus'));
        self::assertSame($all, $this->filtered('unknown'));
    }

    /**
     * @return list<string>
     */
    private function filtered(string $vehicle): array
    {
        $query = self::getContainer()->get(ListAllocationsQuery::class);
        $rows = $query->getPaginator(new AllocationQueryParametersDTO(vehicle: $vehicle), $this->administrator())->getItems();
        $byId = array_flip($this->ids);
        $names = array_map(static fn (array $row): string => $byId[(int) $row['id']], [...$rows]);
        sort($names);

        return $names;
    }

    private function vehicle(string $callSign): Vehicle
    {
        $vehicle = $this->entityManager()->getRepository(Vehicle::class)->findOneBy(['callSign' => $callSign]);
        self::assertInstanceOf(Vehicle::class, $vehicle);

        return $vehicle;
    }

    private function administrator(): User
    {
        return UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
