<?php

declare(strict_types=1);

namespace App\Encounter\Infrastructure\Write;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Contract\Assignment\EncounterBaseData;
use App\Encounter\Contract\Import\EncounterWriterInterface;
use App\Encounter\Domain\Entity\Encounter;
use App\Encounter\Domain\Enum\Gender;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes with SQL instead of the EntityManager, so that an import of many rows keeps no managed objects. The values
 * pass the checks of the Encounter entity first.
 */
final readonly class EncounterWriter implements EncounterWriterInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function create(EncounterBaseData $base): int
    {
        $encounter = $this->checked($base);

        return (int) $this->entityManager->getConnection()->fetchOne(
            'INSERT INTO encounter (hospital_id, key_generation, case_key, anchor_at, age, gender, created_at) VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [$base->hospitalId, $encounter->getKeyGeneration(), $encounter->getCaseKey(), $encounter->getAnchorAt(), $encounter->getAge(), $encounter->getGender()->value, $encounter->getCreatedAt()],
            [Types::INTEGER, Types::INTEGER, Types::STRING, Types::DATETIME_IMMUTABLE, Types::SMALLINT, Types::STRING, Types::DATETIME_IMMUTABLE],
        );
    }

    #[\Override]
    public function update(int $encounterId, EncounterBaseData $base): void
    {
        $encounter = $this->checked($base);

        // Only the primary key in WHERE: with hospital and key generation there, PostgreSQL may scan the hospital's
        // index instead (measured in #2885). A mismatch throws, so the caller's transaction rolls the update back.
        $stored = $this->entityManager->getConnection()->fetchAssociative(
            'UPDATE encounter SET case_key = ?, anchor_at = ?, age = ?, gender = ? WHERE id = ? RETURNING hospital_id, key_generation',
            [$encounter->getCaseKey(), $encounter->getAnchorAt(), $encounter->getAge(), $encounter->getGender()->value, $encounterId],
            [Types::STRING, Types::DATETIME_IMMUTABLE, Types::SMALLINT, Types::STRING, Types::INTEGER],
        );
        if (false === $stored || $base->hospitalId !== (int) $stored['hospital_id'] || $base->keyGeneration !== (int) $stored['key_generation']) {
            throw new \LogicException(sprintf('Encounter %d of hospital %d and key generation %d does not exist.', $encounterId, $base->hospitalId, $base->keyGeneration));
        }
    }

    private function checked(EncounterBaseData $base): Encounter
    {
        /** @var Hospital $hospital */
        $hospital = $this->entityManager->getReference(Hospital::class, $base->hospitalId);

        return new Encounter($hospital, $base->keyGeneration, $base->caseKey, $base->anchorAt, $base->age, Gender::from($base->gender));
    }
}
