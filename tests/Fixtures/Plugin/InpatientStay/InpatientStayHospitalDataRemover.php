<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Contract\Plugin\EncounterHospitalDataRemoverInterface;
use Doctrine\DBAL\Connection;

/**
 * The test plugin's part of the hospital data removal (#1539): stays left without an import.
 *
 * @psalm-suppress UnusedClass Tagged via EncounterHospitalDataRemoverInterface.
 */
final readonly class InpatientStayHospitalDataRemover implements EncounterHospitalDataRemoverInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'inpatient_stay';
    }

    #[\Override]
    public function countForHospital(int $hospitalId): array
    {
        return ['stays' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM test_inpatient_stay WHERE hospital_id = :hospital', ['hospital' => $hospitalId])];
    }

    #[\Override]
    public function clearAuditChangesForHospital(int $hospitalId): void
    {
        // The test plugin has no audited entities.
    }

    #[\Override]
    public function removeForHospital(int $hospitalId): array
    {
        return ['stays' => $this->connection->executeStatement('DELETE FROM test_inpatient_stay WHERE hospital_id = :hospital', ['hospital' => $hospitalId])];
    }
}
