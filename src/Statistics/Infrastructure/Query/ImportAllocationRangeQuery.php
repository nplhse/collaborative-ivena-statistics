<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query;

use App\Statistics\Application\Contract\ImportAllocationRangeReaderInterface;
use App\Statistics\Application\DTO\ImportAllocationRange;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Each end of the range comes from the export range of the import; a missing end falls back to the first
 * allocation, or to one second after the last allocation, of the import in the projection.
 */
final readonly class ImportAllocationRangeQuery implements ImportAllocationRangeReaderInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    #[\Override]
    public function forImport(int $importId): ?ImportAllocationRange
    {
        $import = $this->connection->fetchAssociative(
            <<<'SQL'
SELECT i.hospital_id,
       COALESCE(i.export_starts_at, rows.first_at) AS range_from,
       COALESCE(i.export_ends_at, rows.last_at + INTERVAL '1 second') AS range_to
FROM import i
LEFT JOIN LATERAL (
    SELECT MIN(created_at) AS first_at, MAX(created_at) AS last_at
    FROM allocation_stats_projection WHERE import_id = i.id
) rows ON i.export_starts_at IS NULL OR i.export_ends_at IS NULL
WHERE i.id = :id
SQL,
            ['id' => $importId],
            ['id' => ParameterType::INTEGER],
        );
        if (!\is_array($import) || !is_numeric($import['hospital_id'])) {
            return null;
        }

        return new ImportAllocationRange(
            (int) $import['hospital_id'],
            \is_string($import['range_from']) ? new \DateTimeImmutable($import['range_from']) : null,
            \is_string($import['range_to']) ? new \DateTimeImmutable($import['range_to']) : null,
        );
    }
}
