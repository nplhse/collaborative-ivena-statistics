<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\HospitalDataRemoval;

use App\Encounter\Contract\Plugin\EncounterHospitalDataRemoverInterface;
use App\Shared\Infrastructure\Audit\AuditPersonalValueEraser;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterMatch;
use Cois\Plugin\EdVisit\Domain\Entity\MatchValidationItem;
use Cois\Plugin\EdVisit\Domain\Entity\MatchValidationSample;
use Doctrine\DBAL\Connection;

/**
 * Removes what the ED visit plugin keeps about a hospital beyond its imports (#1539, ADR 052 section 9): validation
 * samples (with their items), matches and carry-overs (with their items), and any ED visit left without an import.
 * Called after the hospital's imports were deleted and before its encounters are. Before the imports are deleted, the
 * audit entries of the hospital's matches, validation samples and validation items lose their `changes`.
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

    /** Audited entities of the hospital and the query that selects their ids. */
    private const array AUDITED = [
        EncounterMatch::class => 'SELECT id FROM encounter_match WHERE hospital_id = :hospital',
        MatchValidationSample::class => 'SELECT id FROM encounter_validation_sample WHERE hospital_id = :hospital',
        MatchValidationItem::class => 'SELECT i.id FROM encounter_validation_item i JOIN encounter_validation_sample s ON s.id = i.sample_id WHERE s.hospital_id = :hospital',
    ];

    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Connection $connection,
        private AuditPersonalValueEraser $auditEraser,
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
    public function clearAuditChangesForHospital(int $hospitalId): void
    {
        foreach (self::AUDITED as $entityClass => $idQuery) {
            $this->auditEraser->clearChangesOfEntitiesSelectedBy($entityClass, $idQuery, ['hospital' => $hospitalId]);
        }
    }

    #[\Override]
    public function removeForHospital(int $hospitalId): array
    {
        $removed = [];
        foreach (self::TABLES as $item => $table) {
            $removed[$item] = (int) $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE hospital_id = :hospital', $table), ['hospital' => $hospitalId]);
        }

        return $removed;
    }
}
