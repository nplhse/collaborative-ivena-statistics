<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Infrastructure\Query;

use Cois\Plugin\EdVisit\Application\Contract\ValidationPoolReaderInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Counts of the validation samples (`encounter_validation_sample`) and their items per hospital (#1402). An
 * item counts as judged once it has a verdict, the same rule as the sample page.
 *
 * @psalm-suppress UnusedClass Wired as the only implementation of ValidationPoolReaderInterface.
 */
final readonly class ValidationPoolQuery implements ValidationPoolReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function poolOf(array $hospitalIds): array
    {
        if ([] === $hospitalIds) {
            return [];
        }

        /** @var list<array{hospital_id: int|string, samples: int|string, items: int|string, judged: int|string, latest_sample: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.hospital_id,
                    COUNT(DISTINCT s.id) AS samples,
                    COUNT(i.id) AS items,
                    COUNT(i.id) FILTER (WHERE i.verdict IS NOT NULL) AS judged,
                    MAX(s.created_at) AS latest_sample
             FROM encounter_validation_sample s
             LEFT JOIN encounter_validation_item i ON i.sample_id = s.id
             WHERE s.hospital_id IN (?)
             GROUP BY s.hospital_id',
            [$hospitalIds],
            [ArrayParameterType::INTEGER],
        );

        $pool = [];
        foreach ($rows as $row) {
            $pool[(int) $row['hospital_id']] = [
                'samples' => (int) $row['samples'],
                'items' => (int) $row['items'],
                'judged' => (int) $row['judged'],
                'latest_sample' => new \DateTimeImmutable($row['latest_sample']),
            ];
        }

        return $pool;
    }
}
