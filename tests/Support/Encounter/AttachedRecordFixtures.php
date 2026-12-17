<?php

declare(strict_types=1);

namespace App\Tests\Support\Encounter;

use App\Encounter\Domain\Entity\Encounter;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A record table of an attaching schema without a bundle (ADR 037): `test_attached_record` references
 * `encounter` with ON DELETE RESTRICT and its import with ON DELETE CASCADE, like a plugin's table. Created
 * inside the test's transaction (DAMA), so it disappears with it.
 *
 * Needs a booted kernel.
 */
trait AttachedRecordFixtures
{
    private function createAttachedRecordTable(): void
    {
        $this->attachedConnection()->executeStatement(
            'CREATE TABLE test_attached_record (id SERIAL PRIMARY KEY, encounter_id INT REFERENCES encounter (id) ON DELETE RESTRICT, import_id INT NOT NULL REFERENCES import (id) ON DELETE CASCADE)',
        );
    }

    private function attachRecord(int $encounterId, int $importId): void
    {
        $this->attachedConnection()->executeStatement('INSERT INTO test_attached_record (encounter_id, import_id) VALUES (?, ?)', [$encounterId, $importId]);
    }

    private function attachedRecordCount(): int
    {
        return (int) $this->attachedConnection()->fetchOne('SELECT COUNT(*) FROM test_attached_record');
    }

    private function attachedConnection(): Connection
    {
        return $this->attachedEntityManager()->getConnection();
    }

    private function attachedEntityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
