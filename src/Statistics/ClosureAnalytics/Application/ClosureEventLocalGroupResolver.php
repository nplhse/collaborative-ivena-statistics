<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application;

use App\Statistics\ClosureAnalytics\Application\Contract\ClosureGroupEventKeyReaderInterface;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureEventLocalGroupRef;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureIntervalRow;

final readonly class ClosureEventLocalGroupResolver
{
    public function __construct(private ClosureGroupEventKeyReaderInterface $eventKeyReader)
    {
    }

    /**
     * @param list<ClosureIntervalRow> $members
     *
     * @return list<ClosureEventLocalGroupRef>
     */
    public function resolve(int $hospitalId, string $currentEventKey, array $members): array
    {
        /** @var array<string, array{count: int, units: array<string, true>}> $grouped */
        $grouped = [];
        foreach ($members as $member) {
            $sourceGroupId = null === $member->sourceGroupId ? '' : trim($member->sourceGroupId);
            if ('' === $sourceGroupId) {
                continue;
            }

            $grouped[$sourceGroupId] ??= ['count' => 0, 'units' => []];
            ++$grouped[$sourceGroupId]['count'];
            $unit = null === $member->closureUnit ? '' : trim($member->closureUnit);
            if ('' !== $unit) {
                $grouped[$sourceGroupId]['units'][$unit] = true;
            }
        }

        if ([] === $grouped) {
            return [];
        }

        // IVENA group ids are usually numeric; PHP turns numeric array keys into int.
        $eventKeys = $this->eventKeyReader->eventKeysForSourceGroups($hospitalId, array_map(strval(...), array_keys($grouped)));
        $refs = [];
        foreach ($grouped as $sourceGroupId => $data) {
            $sourceGroupId = (string) $sourceGroupId;
            $units = array_keys($data['units']);
            sort($units, SORT_NATURAL | SORT_FLAG_CASE);
            $label = 1 === \count($units) ? $units[0] : $sourceGroupId;
            $eventKey = $eventKeys[$sourceGroupId] ?? null;
            $refs[] = new ClosureEventLocalGroupRef(
                $sourceGroupId,
                $label,
                $eventKey,
                $data['count'],
                $units,
                null !== $eventKey && $eventKey === $currentEventKey,
            );
        }

        usort(
            $refs,
            static fn (ClosureEventLocalGroupRef $left, ClosureEventLocalGroupRef $right): int => [$left->label, $left->sourceGroupId]
                <=> [$right->label, $right->sourceGroupId],
        );

        return $refs;
    }
}
