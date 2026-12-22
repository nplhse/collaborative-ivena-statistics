<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\HospitalNotes;

use App\Shared\Application\HospitalDataRemoval\HospitalDataRemovalParticipantInterface;
use Doctrine\DBAL\Connection;

/**
 * Removes the notes of a hospital (#2894). Its step label comes from the plugin's file of the `allocation` domain.
 */
final readonly class HospitalNotesHospitalDataRemover implements HospitalDataRemovalParticipantInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'hospital_notes_test';
    }

    #[\Override]
    public function countForHospital(int $hospitalId): array
    {
        return ['notes' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM test_hospital_note WHERE hospital_id = :hospital', ['hospital' => $hospitalId])];
    }

    #[\Override]
    public function removeForHospital(int $hospitalId): array
    {
        return ['notes' => (int) $this->connection->executeStatement('DELETE FROM test_hospital_note WHERE hospital_id = :hospital', ['hospital' => $hospitalId])];
    }
}
