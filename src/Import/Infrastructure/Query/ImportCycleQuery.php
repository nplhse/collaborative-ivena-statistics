<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Query;

use App\Import\Application\Contracts\ImportCycleReaderInterface;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * One query over the small import table; runs once a day and once per admin hospital list (#770).
 */
final readonly class ImportCycleQuery implements ImportCycleReaderInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function completedAllocationImports(\DateTimeImmutable $since): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
SELECT i.hospital_id, i.created_at
FROM import i
INNER JOIN hospital h ON h.id = i.hospital_id
WHERE h.is_participating = TRUE
  AND i.type = :type
  AND i.status IN (:statuses)
  AND i.created_at >= :since
ORDER BY i.hospital_id, i.created_at
SQL,
            [
                'type' => ImportType::ALLOCATION->value,
                'statuses' => [ImportStatus::COMPLETED->value, ImportStatus::PARTIAL->value],
                'since' => $since->format('Y-m-d H:i:s'),
            ],
            ['statuses' => ArrayParameterType::STRING],
        );

        $imports = [];
        foreach ($rows as $row) {
            $imports[(int) $row['hospital_id']][] = new \DateTimeImmutable((string) $row['created_at']);
        }

        return $imports;
    }
}
