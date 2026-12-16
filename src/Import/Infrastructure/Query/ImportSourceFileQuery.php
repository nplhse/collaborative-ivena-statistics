<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Query;

use App\Import\Application\Contracts\ImportSourceFileReaderInterface;
use App\Import\Domain\Enum\ImportType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Stored source files of imports, for reading them again outside an import run (#2646).
 */
final readonly class ImportSourceFileQuery implements ImportSourceFileReaderInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function sourceFiles(array $types, ?int $hospitalId = null): array
    {
        if ([] === $types) {
            return [];
        }

        $hospitalFilter = null === $hospitalId ? '' : 'AND i.hospital_id = :hospitalId';
        $sql = <<<SQL
SELECT i.id, i.hospital_id, i.file_path
FROM import i
WHERE i.type IN (:types) AND i.raw_data_removed_at IS NULL AND i.file_path <> '' {$hospitalFilter}
ORDER BY i.id
SQL;

        /** @var list<array{id: int|string, hospital_id: int|string, file_path: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            $sql,
            ['types' => array_map(static fn (ImportType $type): string => $type->value, $types), 'hospitalId' => $hospitalId],
            ['types' => ArrayParameterType::STRING, 'hospitalId' => ParameterType::INTEGER],
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'hospital_id' => (int) $row['hospital_id'],
            'file_path' => $row['file_path'],
        ], $rows);
    }
}
