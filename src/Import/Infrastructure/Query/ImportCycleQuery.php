<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Query;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Import\Application\Contracts\ImportCycleReaderInterface;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Two queries over the small import and hospital tables; run once a day and once per admin hospital list (#770,
 * #2101).
 */
final readonly class ImportCycleQuery implements ImportCycleReaderInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function completedAllocationImports(\DateTimeImmutable $since, ?\DateTimeImmutable $until = null): array
    {
        $untilCondition = $until instanceof \DateTimeImmutable ? 'AND i.created_at < :until' : '';
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
SELECT i.hospital_id, i.created_at
FROM import i
INNER JOIN hospital h ON h.id = i.hospital_id
WHERE h.is_participating = TRUE
  AND i.type = :type
  AND i.status IN (:statuses)
  AND i.created_at >= :since
  {$untilCondition}
ORDER BY i.hospital_id, i.created_at
SQL,
            [
                'type' => ImportType::ALLOCATION->value,
                'statuses' => [ImportStatus::COMPLETED->value, ImportStatus::PARTIAL->value],
                'since' => $since->format('Y-m-d H:i:s'),
            ] + ($until instanceof \DateTimeImmutable ? ['until' => $until->format('Y-m-d H:i:s')] : []),
            ['statuses' => ArrayParameterType::STRING],
        );

        $imports = [];
        foreach ($rows as $row) {
            $imports[(int) $row['hospital_id']][] = new \DateTimeImmutable((string) $row['created_at']);
        }

        return $imports;
    }

    #[\Override]
    public function chosenRhythms(?\DateTimeImmutable $until = null): array
    {
        $untilCondition = $until instanceof \DateTimeImmutable ? 'AND i.created_at < :until' : '';
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
SELECT h.id, h.submission_rhythm, MAX(i.created_at) AS last_import
FROM hospital h
LEFT JOIN import i ON i.hospital_id = h.id AND i.type = :type AND i.status IN (:statuses) {$untilCondition}
WHERE h.is_participating = TRUE
  AND h.submission_rhythm IS NOT NULL
GROUP BY h.id, h.submission_rhythm
ORDER BY h.id
SQL,
            [
                'type' => ImportType::ALLOCATION->value,
                'statuses' => [ImportStatus::COMPLETED->value, ImportStatus::PARTIAL->value],
            ] + ($until instanceof \DateTimeImmutable ? ['until' => $until->format('Y-m-d H:i:s')] : []),
            ['statuses' => ArrayParameterType::STRING],
        );

        $rhythms = [];
        foreach ($rows as $row) {
            $rhythm = SubmissionRhythm::tryFrom((string) $row['submission_rhythm']);
            if (!$rhythm instanceof SubmissionRhythm) {
                continue;
            }

            $rhythms[(int) $row['id']] = [
                'rhythm' => $rhythm,
                'lastImport' => null === $row['last_import'] ? null : new \DateTimeImmutable((string) $row['last_import']),
            ];
        }

        return $rhythms;
    }
}
