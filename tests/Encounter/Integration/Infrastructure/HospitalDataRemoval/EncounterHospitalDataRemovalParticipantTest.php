<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\HospitalDataRemoval;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Infrastructure\HospitalDataRemoval\EncounterHospitalDataRemovalParticipant;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\MatchingDataFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The encounter part of the hospital data removal (#1539): one hospital with an IVENA import of one allocation and an
 * ED import of one matched visit; a second hospital with one visit that stays.
 */
#[ResetDatabase]
final class EncounterHospitalDataRemovalParticipantTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use Factories;
    use MatchingDataFixtures;

    public function testTheEncounterImportsPluginDataAndEncountersOfTheHospitalGo(): void
    {
        self::bootKernel();
        $hospital = $this->encounterHospital();
        $ivena = $this->encounterImport($hospital, 'IVENA', ImportType::ALLOCATION);
        $this->allocationAt($hospital, $ivena, '10:00');
        $ed = $this->encounterImport($hospital, 'ED');
        $this->registerEncounterImport($ed);
        $this->visitAt($hospital, $ed, '10:05');
        $this->matchDay($hospital);
        $other = $this->encounterHospital();
        $this->visitAt($other, $this->encounterImport($other, 'ED other'), '10:05');
        $participant = self::getContainer()->get(EncounterHospitalDataRemovalParticipant::class);
        $hospitalId = (int) $hospital->getId();

        $preview = $participant->countForHospital($hospitalId);
        self::assertSame(1, $preview['encounter_imports']);
        self::assertSame(1, $preview['ed_visit_visits']);
        self::assertSame(1, $preview['encounters']);

        $removed = $participant->removeForHospital($hospitalId);

        self::assertSame(1, $removed['encounter_imports']);
        self::assertSame(0, $this->rows('encounter', $hospital));
        self::assertSame(0, $this->rows('ed_visit', $hospital));
        self::assertSame(0, $this->rows('encounter_match', $hospital));
        self::assertSame(1, $this->rows('import', $hospital), 'the IVENA import is left for the import step');
        self::assertSame(1, $this->rows('ed_visit', $other), 'the other hospital keeps its visit');
        self::assertSame(['encounter_imports' => 0], array_intersect_key($participant->removeForHospital($hospitalId), ['encounter_imports' => 1]), 'a second run finds nothing');
    }

    private function registerEncounterImport(Import $import): void
    {
        $this->connection()->insert('encounter_import', [
            'import_id' => $import->getId(),
            'exchange_schema' => 'ed_visit',
            'key_generation' => 1,
            'confirmed_at' => '2026-11-01 10:00:00',
        ]);
    }

    private function rows(string $table, Hospital $hospital): int
    {
        return (int) $this->connection()->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE hospital_id = :id', $table), ['id' => $hospital->getId()]);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
