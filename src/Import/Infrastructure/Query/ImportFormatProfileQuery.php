<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Query;

use App\Import\Application\Contracts\ImportFormatProfileReaderInterface;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Stored format profiles of allocation and closure imports for the variant report (#1993).
 */
final readonly class ImportFormatProfileQuery implements ImportFormatProfileReaderInterface
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * Imports in order of their id; `profile` is null when none was recorded yet (or it cannot be read).
     *
     * @return list<array{id: int, hospital: string, type: ImportType, created_at: \DateTimeImmutable, profile: ?ImportFileFormatProfile}>
     */
    #[\Override]
    public function imports(?int $hospitalId, ?ImportType $type): array
    {
        $types = $type instanceof ImportType ? [$type->value] : [ImportType::ALLOCATION->value, ImportType::CLOSURE->value];
        $sql = <<<'SQL'
SELECT i.id, h.name AS hospital, i.type, i.created_at, i.format_profile
FROM import i
JOIN hospital h ON h.id = i.hospital_id
WHERE i.type IN (:types)
SQL;
        $params = ['types' => $types];
        $paramTypes = ['types' => ArrayParameterType::STRING];
        if (null !== $hospitalId) {
            $sql .= ' AND i.hospital_id = :hospital';
            $params['hospital'] = $hospitalId;
        }

        /** @var list<array{id: int|string, hospital: string, type: string, created_at: string, format_profile: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative($sql.' ORDER BY i.id', $params, $paramTypes);

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'hospital' => $row['hospital'],
            'type' => ImportType::from($row['type']),
            'created_at' => new \DateTimeImmutable($row['created_at']),
            'profile' => null === $row['format_profile']
                ? null
                : ImportFileFormatProfile::fromArray(json_decode($row['format_profile'], true, 512, \JSON_THROW_ON_ERROR)),
        ], $rows);
    }
}
