<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Contract\Plugin\EncounterHospitalDataRemoverInterface;
use Doctrine\DBAL\Connection;

/**
 * The part of the schema `test_visit` in the hospital data removal (#1539, #2714): its visits, which keep the
 * hospital's encounters from being deleted.
 *
 * @psalm-suppress UnusedClass Tagged via EncounterHospitalDataRemoverInterface.
 */
final readonly class TestVisitHospitalDataRemover implements EncounterHospitalDataRemoverInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return TestVisitDimension::SCHEMA;
    }

    #[\Override]
    public function countForHospital(int $hospitalId): array
    {
        return ['visits' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM test_visit WHERE hospital_id = :hospital', ['hospital' => $hospitalId])];
    }

    #[\Override]
    public function clearAuditChangesForHospital(int $hospitalId): void
    {
        // The schema has no audited entities.
    }

    #[\Override]
    public function removeForHospital(int $hospitalId): array
    {
        return ['visits' => $this->connection->executeStatement('DELETE FROM test_visit WHERE hospital_id = :hospital', ['hospital' => $hospitalId])];
    }
}
