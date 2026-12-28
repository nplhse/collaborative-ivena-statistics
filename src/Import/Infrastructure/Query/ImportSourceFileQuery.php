<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Query;

use App\Import\Application\Contracts\ImportSourceFileReaderInterface;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportShortNameReport;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Stored source files of imports, for reading them again outside an import run (#2646).
 */
final readonly class ImportSourceFileQuery implements ImportSourceFileReaderInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function sourceFiles(array $types): array
    {
        if ([] === $types) {
            return [];
        }

        $sql = <<<SQL
SELECT i.id, i.hospital_id, i.type, i.file_path, i.short_name_report
FROM import i
WHERE i.type IN (:types) AND i.raw_data_removed_at IS NULL AND i.file_path <> ''
ORDER BY i.id
SQL;

        /** @var list<array{id: int|string, hospital_id: int|string, type: string, file_path: string, short_name_report: string|null}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            $sql,
            ['types' => array_map(static fn (ImportType $type): string => $type->value, $types)],
            ['types' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'hospital_id' => (int) $row['hospital_id'],
            'type' => ImportType::from($row['type']),
            'file_path' => $row['file_path'],
            'short_name_report' => self::report($row['short_name_report']),
        ], $rows);
    }

    private static function report(?string $json): ?ImportShortNameReport
    {
        $data = null === $json ? null : json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return ImportShortNameReport::fromArray(\is_array($data) ? $data : null);
    }
}
