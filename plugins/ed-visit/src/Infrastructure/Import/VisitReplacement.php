<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Import;

use App\Encounter\Contract\Assignment\EncounterAllocationAssignmentsInterface;
use App\Shared\Infrastructure\Audit\AuditContext;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterMatch;
use Cois\Plugin\EdVisit\Domain\Enum\MatchStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * An `ed_visit` reprocess in which a visit's fingerprint changed (for example an ED admission documented later), ADR
 * 050 / E5 (#2108). Runs inside the reconciliation of EdVisitSchemaHandler, in its transaction.
 *
 * - **Replaced** (exactly one visit of a `case_key` left the file and exactly one new visit with it arrived): the new
 *   visit takes over the old encounter. Its confirmed links become proposals marked "previously confirmed" (kept by
 *   matcher runs, both sides reserved until a person decides); rejected pairs, automatic links and open proposals go,
 *   so the matcher plans the pair again on the new anchor; the effective assignment is released. Validation items
 *   stay as the history of their samples.
 * - **Ambiguous** (several visits on one side): the old encounters release their assignment at once; their visits go as
 *   any visit no longer in the file, and the new rows get new encounters.
 *
 * Changes to the ED matching history go through the ORM under the audit intent `encounter.match.carried_over`; the
 * counts are the import's carry-over report (`encounter_match_carry_over`), shown on its detail page.
 */
final readonly class VisitReplacement
{
    public const string INTENT_CARRIED_OVER = 'encounter.match.carried_over';

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EncounterAllocationAssignmentsInterface $assignments,
        private AuditContext $auditContext,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Pairs the visits no longer in the file with the new rows by case key.
     *
     * @param array<string, array{encounterId: int, caseKey: string}> $removed visits of the import no longer in the file, by fingerprint
     * @param array<string, string>                                   $arrived case key of the new rows that are no known visit, by fingerprint
     *
     * @return array{replacements: array<string, int>, ambiguous: list<int>} old encounter id by new fingerprint; old
     *                                                                       encounters of ambiguous case keys
     */
    public static function pair(array $removed, array $arrived): array
    {
        $removedByKey = [];
        foreach ($removed as $visit) {
            $removedByKey[$visit['caseKey']][] = $visit['encounterId'];
        }
        $arrivedByKey = [];
        foreach ($arrived as $fingerprint => $caseKey) {
            $arrivedByKey[$caseKey][] = (string) $fingerprint;
        }

        $replacements = [];
        $ambiguous = [];
        foreach ($removedByKey as $caseKey => $encounterIds) {
            $fingerprints = $arrivedByKey[$caseKey] ?? [];
            if ([] === $fingerprints) {
                continue;
            }
            if (1 === \count($encounterIds) && 1 === \count($fingerprints)) {
                $replacements[$fingerprints[0]] = $encounterIds[0];
                continue;
            }
            array_push($ambiguous, ...$encounterIds);
        }

        sort($ambiguous);

        return ['replacements' => $replacements, 'ambiguous' => $ambiguous];
    }

    /**
     * Prepares the old encounters for their new visits and releases the assignments of the ambiguous ones, then
     * stores the report. The caller writes the new visits' values onto the old encounters afterwards.
     *
     * @param array<string, int> $replacements old encounter id by new fingerprint
     * @param list<int>          $ambiguous
     */
    public function apply(int $importId, int $hospitalId, array $replacements, array $ambiguous): void
    {
        $connection = $this->entityManager->getConnection();
        if ([] === $replacements && [] === $ambiguous) {
            // The report always belongs to the last reprocess.
            $connection->executeStatement('DELETE FROM encounter_match_carry_over WHERE import_id = ?', [$importId], [Types::INTEGER]);

            return;
        }

        $encounterIds = array_values($replacements);
        $reopened = 0;
        $dropped = 0;
        $this->auditContext->beginIntent(self::INTENT_CARRIED_OVER, [
            'hospital_id' => $hospitalId,
            'import_id' => $importId,
            'replaced_encounter_ids' => $encounterIds,
            'ambiguous_encounter_ids' => $ambiguous,
        ]);
        try {
            $matches = [] === $encounterIds ? [] : $this->entityManager->getRepository(EncounterMatch::class)->findBy(['encounter' => $encounterIds], ['id' => 'ASC']);
            foreach ($matches as $match) {
                if ($match->isPreviouslyConfirmed()) {
                    continue; // offered again already by an earlier reprocess; stays until a person decides
                }
                $status = $match->getStatus();
                if (MatchStatus::Confirmed === $status) {
                    $match->reopenAsPreviouslyConfirmed();
                    ++$reopened;
                } else {
                    $this->entityManager->remove($match);
                    $dropped += MatchStatus::Rejected === $status ? 1 : 0;
                }
            }
            $this->entityManager->flush();
        } finally {
            $this->auditContext->endIntent();
        }

        // Neither the reopened proposals nor the old visits are effective links any more.
        $this->assignments->apply(array_fill_keys([...$encounterIds, ...$ambiguous], null), null);

        $connection->executeStatement(
            <<<'SQL'
INSERT INTO encounter_match_carry_over (import_id, hospital_id, days, prepared_at, restored_at, restored, dropped, ambiguous, replaced_visits)
VALUES (:import, :hospital, '[]', :now, :now, :restored, :dropped, :ambiguous, :replaced)
ON CONFLICT (import_id) DO UPDATE SET
    prepared_at = EXCLUDED.prepared_at, restored_at = EXCLUDED.restored_at, restored = EXCLUDED.restored,
    dropped = EXCLUDED.dropped, ambiguous = EXCLUDED.ambiguous, replaced_visits = EXCLUDED.replaced_visits
SQL,
            [
                'import' => $importId,
                'hospital' => $hospitalId,
                'now' => $this->clock->now(),
                'restored' => $reopened,
                'dropped' => $dropped,
                'ambiguous' => \count($ambiguous),
                'replaced' => \count($replacements),
            ],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
    }
}
