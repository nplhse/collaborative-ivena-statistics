<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Query;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Encounter\Application\Contract\EncountersWithoutRecordsReaderInterface;
use App\Encounter\Application\Display\EncounterRecordCount;
use App\Encounter\Application\Display\EncounterRecordCountRegistry;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The reads behind the encounter list of the back office (#2698), with the test plugin's stays: encounter "two"
 * has two stays, "one" has one, "empty" has none.
 */
#[ResetDatabase]
final class EncountersWithoutRecordsQueryTest extends KernelTestCase
{
    use Factories;

    private int $hospitalId;

    private int $importId;

    /** @var array<string, int> */
    private array $encounters = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $state = StateFactory::createOne();
        $hospital = HospitalFactory::createOne(['owner' => UserFactory::createOne(), 'createdBy' => UserFactory::createOne(), 'state' => $state, 'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state])]);
        $this->hospitalId = (int) $hospital->getId();
        $this->importId = (int) ImportFactory::createOne(['name' => 'stays', 'hospital' => $hospital, 'createdBy' => UserFactory::createOne(), 'type' => ImportType::ENCOUNTER, 'status' => ImportStatus::COMPLETED, 'filePath' => 'dummy/path'])->getId();

        foreach (['two', 'one', 'empty'] as $case) {
            $this->encounters[$case] = $this->encounter($case);
        }
        $this->stay('two', 'a');
        $this->stay('two', 'b');
        $this->stay('one', 'c');
    }

    public function testOnlyTheEncounterWithoutStayHasNoRecords(): void
    {
        $reader = self::getContainer()->get(EncountersWithoutRecordsReaderInterface::class);
        self::assertInstanceOf(EncountersWithoutRecordsReaderInterface::class, $reader);

        self::assertSame([$this->encounters['empty']], $reader->encounterIds());
        self::assertSame([$this->encounters['empty']], $reader->encounterIds([$this->encounters['one'], $this->encounters['empty']]));
        self::assertSame([], $reader->encounterIds([$this->encounters['two']]));
        self::assertSame([], $reader->encounterIds([]));
    }

    public function testTheTestPluginCountsItsStaysPerEncounter(): void
    {
        $registry = self::getContainer()->get(EncounterRecordCountRegistry::class);
        self::assertInstanceOf(EncounterRecordCountRegistry::class, $registry);

        $counts = $registry->forEncounters(array_values($this->encounters));

        $stays = static fn (int $encounter): array => array_map(
            static fn (EncounterRecordCount $count): int => $count->count,
            array_values(array_filter($counts[$encounter] ?? [], static fn (EncounterRecordCount $count): bool => InpatientStayDimension::SCHEMA === $count->schema)),
        );
        self::assertSame([2], $stays($this->encounters['two']));
        self::assertSame([1], $stays($this->encounters['one']));
        self::assertArrayNotHasKey($this->encounters['empty'], $counts);
    }

    private function encounter(string $case): int
    {
        return (int) $this->connection()->fetchOne(
            "INSERT INTO encounter (hospital_id, key_generation, case_key, anchor_at, age, sex, created_at) VALUES (?, 1, ?, '2026-10-12 12:00:00', 40, 'F', '2026-10-12 12:00:00') RETURNING id",
            [$this->hospitalId, hash('sha256', $case)],
        );
    }

    private function stay(string $case, string $stay): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO test_inpatient_stay (hospital_id, key_generation, import_id, encounter_id, stay_fingerprint, case_key, admitted_at, discharge_diagnosis, discharged_at)
             VALUES (?, 1, ?, ?, ?, ?, '2026-10-12 17:20:00', 'J18.9', NULL)",
            [$this->hospitalId, $this->importId, $this->encounters[$case], hash('sha256', 'stay|'.$stay), hash('sha256', $case)],
        );
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
