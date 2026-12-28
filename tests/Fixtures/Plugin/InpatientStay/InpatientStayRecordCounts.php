<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Contract\Display\EncounterRecordCountProviderInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The test plugin's stays per encounter in the encounter list of the back office (#2698).
 *
 * @psalm-suppress UnusedClass Tagged via EncounterRecordCountProviderInterface.
 */
final readonly class InpatientStayRecordCounts implements EncounterRecordCountProviderInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function schema(): string
    {
        return InpatientStayDimension::SCHEMA;
    }

    #[\Override]
    public function recordCounts(array $encounterIds): array
    {
        /** @var list<array{encounter_id: int|string, records: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT encounter_id, COUNT(*) AS records FROM test_inpatient_stay WHERE encounter_id IN (:ids) GROUP BY encounter_id',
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
