<?php

declare(strict_types=1);

namespace App\DataFixtures\Generator\Infrastructure\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Reads what the data generator stored before: synthetic imports by their file path marker, and the data of a hospital.
 */
final readonly class SyntheticImportQuery
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Whether the hospital has an import whose file path matches one of the patterns, or allocations or closures of
     * any import in [$from, $to).
     */
    public function hasMonthData(int $hospitalId, string $allocationsPattern, string $closuresPattern, \DateTimeImmutable $from, \DateTimeImmutable $to): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM import i
             WHERE i.hospital_id = :hospital
               AND (i.file_path LIKE :allocations
                    OR i.file_path LIKE :closures
                    OR EXISTS (SELECT 1 FROM allocation a WHERE a.import_id = i.id AND a.created_at >= :from AND a.created_at < :to)
                    OR EXISTS (SELECT 1 FROM closure_interval c WHERE c.import_id = i.id AND c.starts_at >= :from AND c.starts_at < :to))
             LIMIT 1',
            [
                'hospital' => $hospitalId,
                'allocations' => $allocationsPattern,
                'closures' => $closuresPattern,
                'from' => $from->format('Y-m-d H:i:s'),
                'to' => $to->format('Y-m-d H:i:s'),
            ],
        );
    }

    public function hasImportMatching(int $hospitalId, string $pattern): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM import WHERE hospital_id = :hospital AND file_path LIKE :marker LIMIT 1',
            ['hospital' => $hospitalId, 'marker' => $pattern],
        );
    }

    /**
     * Imports of any hospital whose file path matches the pattern, oldest first, with the hospital name and upload day.
     *
     * @return list<array{id: int, hospital_id: int, name: string, day: string}>
     */
    public function importsMatching(string $pattern): array
    {
        /** @var list<array{id: int|string, hospital_id: int|string, name: string, day: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT i.id, i.hospital_id, h.name, CAST(i.created_at AS date) AS day
             FROM import i JOIN hospital h ON h.id = i.hospital_id
             WHERE i.file_path LIKE :marker ORDER BY i.id',
            ['marker' => $pattern],
        );

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'hospital_id' => (int) $row['hospital_id'], 'name' => $row['name'], 'day' => $row['day']], $rows);
    }

    /**
     * Distinct upload days of the given imports, or of all imports when $importIds is null.
     *
     * @param list<int>|null $importIds
     *
     * @return list<string> days as Y-m-d, ascending
     */
    public function uploadDays(?array $importIds): array
    {
        $sql = 'SELECT DISTINCT CAST(created_at AS date) AS day FROM import';
        $params = [];
        $types = [];
        if (null !== $importIds) {
            $sql .= ' WHERE id IN (:ids)';
            $params['ids'] = $importIds;
            $types['ids'] = ArrayParameterType::INTEGER;
        }

        /** @var list<string> $days */
        $days = $this->connection->fetchFirstColumn($sql.' ORDER BY day', $params, $types);

        return $days;
    }

    /**
     * The newest allocation or closure start of the hospital, or null when it has none.
     */
    public function newestDataAt(int $hospitalId): ?string
    {
        $newest = $this->connection->fetchOne(
            'SELECT GREATEST(
                (SELECT MAX(created_at) FROM allocation WHERE hospital_id = :hospital),
                (SELECT MAX(starts_at) FROM closure_interval WHERE hospital_id = :hospital))',
            ['hospital' => $hospitalId],
        );

        return \is_string($newest) ? $newest : null;
    }
}
