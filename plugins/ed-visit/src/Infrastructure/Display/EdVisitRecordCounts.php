<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Display;

use App\Encounter\Contract\Display\EncounterRecordCountProviderInterface;
use Cois\Plugin\EdVisit\Application\Dimension\EdVisitDimension;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * ED visits per encounter in the encounter list of the back office (#2698).
 *
 * @psalm-suppress UnusedClass Tagged via EncounterRecordCountProviderInterface.
 */
final readonly class EdVisitRecordCounts implements EncounterRecordCountProviderInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function schema(): string
    {
        return EdVisitDimension::SCHEMA;
    }

    #[\Override]
    public function recordCounts(array $encounterIds): array
    {
        /** @var list<array{encounter_id: int|string, records: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT encounter_id, COUNT(*) AS records FROM ed_visit WHERE encounter_id IN (:ids) GROUP BY encounter_id',
            ['ids' => $encounterIds],
            ['ids' => ArrayParameterType::INTEGER],
        );

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['encounter_id']] = (int) $row['records'];
        }

        return $counts;
    }
}
