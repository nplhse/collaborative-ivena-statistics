<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Matching\CarryOver;

use App\Allocation\Domain\Entity\Allocation;
use App\Encounter\Contract\Assignment\EncounterAllocationAssignmentsInterface;
use App\Encounter\Contract\Assignment\EncounterHospitalLockInterface;
use App\Encounter\Domain\Entity\Encounter;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Application\Matching\CarryOverResult;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterMatch;
use Cois\Plugin\EdVisit\Domain\Entity\PlausibilitySnapshot;
use Cois\Plugin\EdVisit\Domain\Enum\MatchStatus;
use Cois\Plugin\EdVisit\Infrastructure\Repository\EncounterMatchRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Writes the decisions kept before a rerun of an allocation import for its new allocations (ADR 050, #2108); the
 * kept match validation items follow in the same transaction and audit intent (ValidationItemRestorer).
 *
 * An item is restored for the one allocation of the hospital with its carry-over key, with its original
 * `decided_by`, `decided_at`, score, contributions, pass and matcher version (not rescored). It is
 *
 * - **ambiguous** when the key matches several allocations, or when two kept `confirmed` links claim the same
 *   allocation or the same encounter;
 * - **dropped** when no allocation has the key, the encounter is gone, the pair already carries another manual
 *   decision, or (for `confirmed`) the allocation or the encounter has an effective link to another partner.
 *
 * A pair that is already decided the same way counts as restored. An automatic link or proposal of the pair is
 * replaced by the decision. Everything runs in one transaction under the encounter hospital lock (the matcher and
 * the review take it too) and the audit intent `encounter.match.carried_over`; the effective assignments of the
 * touched encounters follow, with the original decider as `allocation_assigned_by`.
 */
final readonly class MatchDecisionRestorer
{
    public const string INTENT_CARRIED_OVER = 'encounter.match.carried_over';

    private const string AMBIGUOUS = 'ambiguous';
    private const string DROPPED = 'dropped';
    private const string RESTORED = 'restored';

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MatchCarryOverStore $store,
        private EncounterMatchRepository $matches,
        private EncounterAllocationAssignmentsInterface $assignments,
        private EncounterHospitalLockInterface $hospitalLock,
        private AuditContext $auditContext,
        private ClockInterface $clock,
        private ValidationItemRestorer $validationItems,
        #[Autowire(param: 'app.encounter.matching.carry_over_retention_days')]
        private int $retentionDays,
    ) {
    }

    /**
     * Restores the pending carry-over of the import, if any.
     *
     * @return array{hospitalId: int, days: list<string>, result: CarryOverResult}|null null without pending carry-over
     */
    public function restore(int $importId): ?array
    {
        $pending = $this->store->pending($importId);
        if (null === $pending) {
            return null;
        }

        $result = $this->entityManager->wrapInTransaction(function () use ($importId, $pending): CarryOverResult {
            $this->hospitalLock->lock($pending['hospitalId']);
            $now = $this->clock->now();
            $items = $this->store->items($pending['id']);
            $validationItems = $this->store->validationItems($pending['id']);

            $expired = $pending['preparedAt'] < $now->modify(sprintf('-%d days', $this->retentionDays));
            $outcomes = $expired
                ? array_fill_keys(array_map(static fn (CarryOverItem $item): int => $item->id, $items), [self::DROPPED, null])
                : $this->classify($pending['hospitalId'], $items, $this->store->targets($pending['id'], $pending['hospitalId'], $pending['days']));
            $validationOutcomes = $expired
                ? array_fill_keys(array_map(static fn (CarryOverValidationItem $item): int => $item->id, $validationItems), [ValidationItemRestorer::DROPPED, null])
                : $this->validationItems->classify($pending['hospitalId'], $validationItems, $this->store->targets($pending['id'], $pending['hospitalId'], $pending['days'], validation: true));

            $count = static fn (array $outcomes, string $kind): int => \count(array_filter($outcomes, static fn (array $outcome): bool => $kind === $outcome[0]));
            $result = new CarryOverResult(
                restored: $count($outcomes, self::RESTORED),
                dropped: $count($outcomes, self::DROPPED),
                ambiguous: $count($outcomes, self::AMBIGUOUS),
                validationRestored: $count($validationOutcomes, ValidationItemRestorer::RESTORED),
                validationDropped: $count($validationOutcomes, ValidationItemRestorer::DROPPED),
                validationAmbiguous: $count($validationOutcomes, ValidationItemRestorer::AMBIGUOUS),
            );

            $this->auditContext->beginIntent(self::INTENT_CARRIED_OVER, [
                'hospital_id' => $pending['hospitalId'],
                'import_id' => $importId,
                'restored' => $result->restored,
                'dropped' => $result->dropped,
                'ambiguous' => $result->ambiguous,
                'validation_restored' => $result->validationRestored,
                'validation_dropped' => $result->validationDropped,
                'validation_ambiguous' => $result->validationAmbiguous,
                'expired' => $expired,
                'items' => array_map(static fn (CarryOverItem $item): array => [
                    'previous_allocation_id' => $item->sourceAllocationId,
                    'allocation_id' => $outcomes[$item->id][1],
                    'encounter_id' => $item->encounterId,
                    'status' => $item->status->value,
                    'outcome' => $outcomes[$item->id][0],
                ], $items),
                'validation_items' => array_map(static fn (CarryOverValidationItem $item): array => [
                    'previous_item_id' => $item->sourceItemId,
                    'previous_allocation_id' => $item->sourceAllocationId,
                    'allocation_id' => $validationOutcomes[$item->id][1],
                    'sample_id' => $item->sampleId,
                    'position' => $item->position,
                    'verdict' => $item->verdict?->value,
                    'outcome' => $validationOutcomes[$item->id][0],
                ], $validationItems),
            ]);
            try {
                $this->write($pending['hospitalId'], $items, $outcomes);
                $this->validationItems->write($validationItems, $validationOutcomes);
            } finally {
                $this->auditContext->endIntent();
            }

            $this->store->finish($pending['id'], $result, $now);

            return $result;
        });

        return ['hospitalId' => $pending['hospitalId'], 'days' => $pending['days'], 'result' => $result];
    }

    /**
     * @param list<CarryOverItem>   $items
     * @param array<int, list<int>> $targets allocation ids with the item's key, by item id
     *
     * @return array<int, array{0: string, 1: int|null}> outcome and target allocation (when written or already
     *                                                   decided) by item id
     */
    private function classify(int $hospitalId, array $items, array $targets): array
    {
        $encounters = $this->existingEncounters($hospitalId, $items);
        $pairs = $this->storedPairs(array_merge([], ...array_values($targets)), $encounters);

        // Kept links that compete for one allocation or one encounter: none of them can be restored.
        $claimsOfAllocation = [];
        $claimsOfEncounter = [];
        foreach ($items as $item) {
            $target = $targets[$item->id] ?? [];
            if (MatchStatus::Confirmed === $item->status && 1 === \count($target)) {
                $claimsOfAllocation[$target[0]] = ($claimsOfAllocation[$target[0]] ?? 0) + 1;
                $claimsOfEncounter[$item->encounterId] = ($claimsOfEncounter[$item->encounterId] ?? 0) + 1;
            }
        }

        $outcomes = [];
        foreach ($items as $item) {
            $target = $targets[$item->id] ?? [];
            if (\count($target) > 1) {
                $outcomes[$item->id] = [self::AMBIGUOUS, null];
                continue;
            }
            if ([] === $target || !isset($encounters[$item->encounterId])) {
                $outcomes[$item->id] = [self::DROPPED, null];
                continue;
            }

            $allocationId = $target[0];
            if (MatchStatus::Confirmed === $item->status
                && (($claimsOfAllocation[$allocationId] ?? 0) > 1 || ($claimsOfEncounter[$item->encounterId] ?? 0) > 1)) {
                $outcomes[$item->id] = [self::AMBIGUOUS, null];
                continue;
            }

            $stored = $pairs['pair'][$allocationId][$item->encounterId] ?? null;
            if (null !== $stored && $stored->isManual()) {
                $outcomes[$item->id] = [$stored === $item->status ? self::RESTORED : self::DROPPED, $allocationId];
                continue;
            }

            if (MatchStatus::Confirmed === $item->status) {
                $allocationLink = $pairs['effectiveOfAllocation'][$allocationId] ?? null;
                $encounterLink = $pairs['effectiveOfEncounter'][$item->encounterId] ?? null;
                if ((null !== $allocationLink && $allocationLink !== $item->encounterId)
                    || (null !== $encounterLink && $encounterLink !== $allocationId)) {
                    $outcomes[$item->id] = [self::DROPPED, null];
                    continue;
                }
            }

            $outcomes[$item->id] = [self::RESTORED, $allocationId];
        }

        return $outcomes;
    }

    /**
     * @param list<CarryOverItem>                       $items
     * @param array<int, array{0: string, 1: int|null}> $outcomes
     */
    private function write(int $hospitalId, array $items, array $outcomes): void
    {
        $connection = $this->entityManager->getConnection();
        $written = [];
        foreach ($items as $item) {
            [$outcome, $allocationId] = $outcomes[$item->id];
            if (self::RESTORED !== $outcome || null === $allocationId) {
                continue;
            }

            // An automatic link or proposal of the pair gives way; a pair already decided this way stays as it is.
            $replaced = (int) $connection->executeStatement(
                "DELETE FROM encounter_match WHERE allocation_id = ? AND encounter_id = ? AND status NOT IN ('confirmed', 'rejected')",
                [$allocationId, $item->encounterId],
                [Types::INTEGER, Types::INTEGER],
            );
            $alreadyDecided = 0 === $replaced && false !== $connection->fetchOne(
                'SELECT 1 FROM encounter_match WHERE allocation_id = ? AND encounter_id = ?',
                [$allocationId, $item->encounterId],
            );
            if ($alreadyDecided) {
                continue;
            }

            $allocation = $this->entityManager->getReference(Allocation::class, $allocationId);
            $encounter = $this->entityManager->getReference(Encounter::class, $item->encounterId);
            \assert($allocation instanceof Allocation && $encounter instanceof Encounter);
            $match = new EncounterMatch(
                allocation: $allocation,
                encounter: $encounter,
                status: MatchStatus::Proposed,
                timeAnchor: $item->timeAnchor,
                timeDifferenceMinutes: $item->timeDifferenceMinutes,
                createdAt: $item->createdAt,
                score: $item->score,
                points: $item->points,
                contributions: $item->contributions,
                pass: $item->pass,
                matcherVersion: $item->matcherVersion,
                conflict: $item->conflict,
                plausibilitySnapshot: null === $item->plausibilitySnapshotId ? null : $this->entityManager->find(PlausibilitySnapshot::class, $item->plausibilitySnapshotId),
                plausibilityLevel: $item->plausibilityLevel,
                plausibilityDecisive: $item->plausibilityDecisive,
            );
            $decidedBy = null === $item->decidedById ? null : $this->entityManager->find(User::class, $item->decidedById);
            $match->carryOverDecision($item->status, $decidedBy, $item->decidedAt);
            $this->entityManager->persist($match);
            $written[$item->encounterId] = $item->decidedById;
        }

        if ([] === $written) {
            return;
        }

        $this->entityManager->flush();
        $this->matches->deleteProposalsTouchingLinks($hospitalId);

        // The effective assignment follows the ED matching history, recorded as assigned by the original decider.
        $effective = $this->matches->effectiveAllocationByEncounter(array_keys($written));
        $byDecider = [];
        foreach ($effective as $encounterId => $allocationId) {
            $byDecider[$written[$encounterId] ?? 0][$encounterId] = $allocationId;
        }
        foreach ($byDecider as $deciderId => $allocationByEncounter) {
            $this->assignments->apply($allocationByEncounter, 0 === $deciderId ? null : $deciderId);
        }
    }

    /**
     * @param list<CarryOverItem> $items
     *
     * @return array<int, true> ids of the items' encounters that still exist in the hospital
     */
    private function existingEncounters(int $hospitalId, array $items): array
    {
        $ids = array_values(array_unique(array_map(static fn (CarryOverItem $item): int => $item->encounterId, $items)));
        if ([] === $ids) {
            return [];
        }

        $existing = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id FROM encounter WHERE hospital_id = ? AND id IN (?)',
            [$hospitalId, $ids],
            [Types::INTEGER, ArrayParameterType::INTEGER],
        );

        return array_fill_keys(array_map(intval(...), $existing), true);
    }

    /**
     * The stored pairs touching the target allocations or the kept encounters.
     *
     * @param list<int>        $allocationIds
     * @param array<int, true> $encounters
     *
     * @return array{pair: array<int, array<int, MatchStatus>>, effectiveOfAllocation: array<int, int>, effectiveOfEncounter: array<int, int>}
     */
    private function storedPairs(array $allocationIds, array $encounters): array
    {
        $stored = ['pair' => [], 'effectiveOfAllocation' => [], 'effectiveOfEncounter' => []];
        if ([] === $allocationIds && [] === $encounters) {
            return $stored;
        }

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT allocation_id, encounter_id, status FROM encounter_match WHERE allocation_id IN (?) OR encounter_id IN (?)',
            [[] === $allocationIds ? [0] : $allocationIds, [] === $encounters ? [0] : array_keys($encounters)],
            [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER],
        );
        foreach ($rows as $row) {
            $allocationId = (int) $row['allocation_id'];
            $encounterId = (int) $row['encounter_id'];
            $status = MatchStatus::from((string) $row['status']);
            $stored['pair'][$allocationId][$encounterId] = $status;
            if ($status->isEffective()) {
                $stored['effectiveOfAllocation'][$allocationId] = $encounterId;
                $stored['effectiveOfEncounter'][$encounterId] = $allocationId;
            }
        }

        return $stored;
    }
}
