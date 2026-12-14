<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Matching\CarryOver;

use App\Allocation\Domain\Entity\Allocation;
use App\Encounter\Domain\Entity\Encounter;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Domain\Entity\MatchValidationItem;
use Cois\Plugin\EdVisit\Domain\Entity\MatchValidationSample;
use Cois\Plugin\EdVisit\Domain\Entity\PlausibilitySnapshot;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Writes the match validation items kept before a rerun of an allocation import for its new allocations (ADR 050,
 * #2108), as part of MatchDecisionRestorer's transaction and audit intent.
 *
 * An item is drawn again in its sample and position for the one allocation of the hospital with its carry-over key,
 * with the sampled state, the verdict, its replacement visit, person and time as kept. It is **ambiguous** when the key
 * matches several allocations, and **dropped** when no allocation has the key, the sample or the item's visit is gone,
 * or another item holds its position now. A replacement visit that is gone is left out, as `ON DELETE SET NULL` would.
 * The link decisions a verdict made are carried over with the other decisions, not here.
 */
final readonly class ValidationItemRestorer
{
    public const string AMBIGUOUS = 'ambiguous';
    public const string DROPPED = 'dropped';
    public const string RESTORED = 'restored';

    /** @psalm-suppress PossiblyUnusedMethod Autowired. */
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param list<CarryOverValidationItem> $items
     * @param array<int, list<int>>         $targets allocation ids with the item's key, by item id
     *
     * @return array<int, array{0: string, 1: int|null}> outcome and target allocation by item id
     */
    public function classify(int $hospitalId, array $items, array $targets): array
    {
        $connection = $this->entityManager->getConnection();
        $samples = $this->existing(
            'SELECT id FROM encounter_validation_sample WHERE hospital_id = ? AND id IN (?)',
            $hospitalId,
            array_map(static fn (CarryOverValidationItem $item): int => $item->sampleId, $items),
        );
        $encounters = $this->existing(
            'SELECT id FROM encounter WHERE hospital_id = ? AND id IN (?)',
            $hospitalId,
            array_values(array_filter(array_map(static fn (CarryOverValidationItem $item): ?int => $item->encounterId, $items))),
        );

        $outcomes = [];
        foreach ($items as $item) {
            $target = $targets[$item->id] ?? [];
            if (\count($target) > 1) {
                $outcomes[$item->id] = [self::AMBIGUOUS, null];
                continue;
            }
            $positionTaken = false !== $connection->fetchOne(
                'SELECT 1 FROM encounter_validation_item WHERE sample_id = ? AND position = ?',
                [$item->sampleId, $item->position],
            );
            if ([] === $target || !isset($samples[$item->sampleId]) || $positionTaken
                || (null !== $item->encounterId && !isset($encounters[$item->encounterId]))) {
                $outcomes[$item->id] = [self::DROPPED, null];
                continue;
            }

            $outcomes[$item->id] = [self::RESTORED, $target[0]];
        }

        return $outcomes;
    }

    /**
     * @param list<CarryOverValidationItem>             $items
     * @param array<int, array{0: string, 1: int|null}> $outcomes
     */
    public function write(array $items, array $outcomes): void
    {
        $written = false;
        foreach ($items as $item) {
            [$outcome, $allocationId] = $outcomes[$item->id];
            if (self::RESTORED !== $outcome || null === $allocationId) {
                continue;
            }

            $sample = $this->entityManager->getReference(MatchValidationSample::class, $item->sampleId);
            $allocation = $this->entityManager->getReference(Allocation::class, $allocationId);
            \assert($sample instanceof MatchValidationSample && $allocation instanceof Allocation);
            $validationItem = new MatchValidationItem(
                sample: $sample,
                position: $item->position,
                stratum: $item->stratum,
                allocation: $allocation,
                encounter: $this->find(Encounter::class, $item->encounterId),
                band: $item->band,
                sampledStatus: $item->sampledStatus,
                score: $item->score,
                points: $item->points,
                pass: $item->pass,
                matcherVersion: $item->matcherVersion,
                plausibilitySnapshot: $this->find(PlausibilitySnapshot::class, $item->plausibilitySnapshotId),
                plausibilityDecisive: $item->plausibilityDecisive ?? false,
            );
            $validationItem->carryOver(
                $item->plausibilityDecisive,
                $item->verdict,
                $this->find(Encounter::class, $item->replacementEncounterId),
                $this->find(User::class, $item->decidedById),
                $item->decidedAt,
            );
            $this->entityManager->persist($validationItem);
            $written = true;
        }

        if ($written) {
            $this->entityManager->flush();
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T|null
     */
    private function find(string $class, ?int $id): ?object
    {
        return null === $id ? null : $this->entityManager->find($class, $id);
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, true>
     */
    private function existing(string $sql, int $hospitalId, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ([] === $ids) {
            return [];
        }

        $existing = $this->entityManager->getConnection()->fetchFirstColumn($sql, [$hospitalId, $ids], [Types::INTEGER, ArrayParameterType::INTEGER]);

        return array_fill_keys(array_map(intval(...), $existing), true);
    }
}
