<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\HospitalDataRemoval;

use App\Encounter\Contract\Plugin\EncounterHospitalDataRemoverInterface;
use Doctrine\DBAL\Connection;

/**
 * Removes what the ED visit plugin keeps about a hospital beyond its imports (#1539, ADR 052 section 9): validation
 * samples (with their items), matches and carry-overs (with their items), and any ED visit left without an import.
 * Called after the hospital's imports were deleted and before its encounters are.
 *
 * @psalm-suppress UnusedClass Tagged via EncounterHospitalDataRemoverInterface.
 */
final readonly class EdVisitHospitalDataRemover implements EncounterHospitalDataRemoverInterface
{
    /** Tables keyed by hospital, in the order they are deleted; the item tables cascade. */
    private const array TABLES = [
        'validation_samples' => 'encounter_validation_sample',
        'matches' => 'encounter_match',
        'carry_overs' => 'encounter_match_carry_over',
        'visits' => 'ed_visit',
    ];

    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function key(): string
    {
        return 'ed_visit';
    }

    #[\Override]
    public function countForHospital(int $hospitalId): array
    {
        $counts = [];
        foreach (self::TABLES as $item => $table) {
            $counts[$item] = (int) $this->connection->fetchOne(\sprintf('SELECT COUNT(*) FROM %s WHERE hospital_id = :hospital', $table), ['hospital' => $hospitalId]);
        }

        return $counts;
    }

    #[\Override]
    public function removeForHospital(int $hospitalId): array
    {
        $removed = [];
        foreach (self::TABLES as $item => $table) {
            $removed[$item] = $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE hospital_id = :hospital', $table), ['hospital' => $hospitalId]);
        }

        return $removed;
    }
}
