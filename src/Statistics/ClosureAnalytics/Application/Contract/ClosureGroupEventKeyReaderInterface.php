<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Contract;

interface ClosureGroupEventKeyReaderInterface
{
    /**
     * The key of the group event of each IVENA source group of a hospital. Groups without such an event are missing.
     *
     * @param list<string> $sourceGroupIds
     *
     * @return array<string, string> source group id => event key
     */
    public function eventKeysForSourceGroups(int $hospitalId, array $sourceGroupIds): array;
}
