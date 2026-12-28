<?php

declare(strict_types=1);

namespace App\Tests\Support\Encounter;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Encounter\Domain\Entity\Encounter;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Hand-checkable encounter data: one visit per calendar day, identified by its date.
 *
 * The same date in the same hospital gives the same fingerprint, so two imports that both contain
 * "2026-10-12" contain the same visit. Needs a booted kernel and Foundry's PHPUnit extension.
 */
trait EncounterDataFixtures
{
    private function encounterHospital(): Hospital
    {
        $state = StateFactory::createOne();

        return HospitalFactory::createOne([
            'owner' => UserFactory::createOne(),
            'createdBy' => UserFactory::createOne(),
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
        ]);
    }

    /**
     * Owning import of directly inserted visits. Without encounter state (EncounterImport): these tests
     * do not run the import; EncounterImportRunner does.
     */
    private function encounterImport(Hospital $hospital, string $name, ImportType $type = ImportType::ENCOUNTER): Import
    {
        return ImportFactory::createOne([
            'name' => $name,
            'hospital' => $hospital,
            'createdBy' => UserFactory::createOne(),
            'type' => $type,
            'status' => ImportStatus::COMPLETED,
            'filePath' => 'dummy/path',
        ]);
    }

    /**
     * A visit of the test schema `test_visit` with its encounter, as TestVisitHandler writes it (#2714), arriving at
     * $arrivedAt. The same label is the same visit (TestVisitFileBuilder::fingerprint).
     *
     * @return int the encounter id
     */
    private function insertTestVisit(Hospital $hospital, Import $import, string $label, string $case, string $arrivedAt = '2026-10-12 08:15', int $keyGeneration = 1): int
    {
        $connection = $this->encounterEntityManager()->getConnection();
        $encounterId = (int) $connection->fetchOne(
            "INSERT INTO encounter (hospital_id, key_generation, case_key, anchor_at, age, gender, created_at) VALUES (?, ?, ?, ?, 54, 'F', ?) RETURNING id",
            [$hospital->getId(), $keyGeneration, TestVisitFileBuilder::caseKey($case), $arrivedAt, $arrivedAt],
        );
        $connection->executeStatement(
            'INSERT INTO test_visit (hospital_id, key_generation, import_id, encounter_id, visit_fingerprint, arrived_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$hospital->getId(), $keyGeneration, $import->getId(), $encounterId, TestVisitFileBuilder::fingerprint($label), $arrivedAt],
        );

        return $encounterId;
    }

    /**
     * One test visit per day at 08:15, labelled and with the case of its day.
     *
     * @param list<string> $days
     *
     * @return array<string, int> encounter id by day
     */
    private function insertTestVisitsOn(Hospital $hospital, Import $import, array $days, int $keyGeneration = 1): array
    {
        $ids = [];
        foreach ($days as $day) {
            $ids[$day] = $this->insertTestVisit($hospital, $import, $day, $day, $day.' 08:15', $keyGeneration);
        }

        return $ids;
    }

    private function encounterEntityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
