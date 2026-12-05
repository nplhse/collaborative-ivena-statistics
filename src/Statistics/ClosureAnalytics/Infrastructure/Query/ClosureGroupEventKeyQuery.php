<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Query;

use App\Statistics\ClosureAnalytics\Application\Contract\ClosureGroupEventKeyReaderInterface;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureEventType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class ClosureGroupEventKeyQuery implements ClosureGroupEventKeyReaderInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function eventKeysForSourceGroups(int $hospitalId, array $sourceGroupIds): array
    {
        if ([] === $sourceGroupIds) {
            return [];
        }

        $rows = $this->connection->fetchAllKeyValue(
            <<<'SQL'
SELECT source_group_id, id::text
FROM closure_event
WHERE hospital_id = :hospital
  AND event_type = :event_type
  AND source_group_id IN (:source_group_ids)
SQL,
            [
                'hospital' => $hospitalId,
                'event_type' => ClosureEventType::Group->value,
                'source_group_ids' => $sourceGroupIds,
            ],
            [
                'hospital' => ParameterType::INTEGER,
                'event_type' => ParameterType::STRING,
                'source_group_ids' => ArrayParameterType::STRING,
            ],
        );

        // PHP turns numeric keys into int again; a lookup by the string id still finds them.
        $keys = [];
        foreach ($rows as $sourceGroupId => $eventKey) {
            $keys[(string) $sourceGroupId] = (string) $eventKey;
        }

        return $keys;
    }
}
