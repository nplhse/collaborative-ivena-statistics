<?php

declare(strict_types=1);

namespace App\DataFixtures\SampleData\Infrastructure\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Finds the existing synthetic allocations that a plugin can extend (ADR 061).
 *
 * An import is synthetic when its path starts with `synthetic/` (SyntheticImportMarker, and the imports of plugins).
 */
final readonly class SampleDataHospitalsQuery
{
    public function __construct(private Connection $connection)
    {
    }

    public function find(): SampleDataHospitals
    {
        /** @var list<array{id: int|string, name: string, first_day: string, last_day: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
            SELECT h.id, h.name, MIN(a.created_at)::date AS first_day, MAX(a.created_at)::date AS last_day
            FROM allocation a
            JOIN import i ON i.id = a.import_id
            JOIN hospital h ON h.id = a.hospital_id
            WHERE i.file_path LIKE 'synthetic/%'
            GROUP BY h.id, h.name
            ORDER BY h.id
            SQL,
        );
        if ([] === $rows) {
            return new SampleDataHospitals([], [], null, null);
        }

        $real = $this->withRealImports(
            array_map(static fn (array $row): int => (int) $row['id'], $rows),
            min(array_column($rows, 'first_day')),
            max(array_column($rows, 'last_day')),
        );
        $skipped = array_values(array_filter($rows, static fn (array $row): bool => \in_array((int) $row['id'], $real, true)));
        $usable = array_values(array_filter($rows, static fn (array $row): bool => !\in_array((int) $row['id'], $real, true)));

        return new SampleDataHospitals(
            array_map(static fn (array $row): int => (int) $row['id'], $usable),
            array_column($skipped, 'name'),
            [] === $usable ? null : new \DateTimeImmutable(min(array_column($usable, 'first_day'))),
            [] === $usable ? null : new \DateTimeImmutable(max(array_column($usable, 'last_day'))),
        );
    }

    /**
     * An import without an export period, for example of encounter data, counts for every period.
     *
     * @param list<int> $hospitalIds
     *
     * @return list<int>
     */
    private function withRealImports(array $hospitalIds, string $firstDay, string $lastDay): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            <<<'SQL'
            SELECT DISTINCT i.hospital_id
            FROM import i
            WHERE i.hospital_id IN (:hospitals)
              AND (i.file_path IS NULL OR i.file_path NOT LIKE 'synthetic/%')
              AND (
                  i.export_starts_at IS NULL
                  OR i.export_ends_at IS NULL
                  OR (i.export_starts_at::date <= :last AND i.export_ends_at::date >= :first)
                  OR EXISTS (SELECT 1 FROM allocation a WHERE a.import_id = i.id AND a.created_at::date BETWEEN :first AND :last)
                  OR EXISTS (SELECT 1 FROM closure_interval c WHERE c.import_id = i.id AND c.starts_at::date <= :last AND c.ends_at::date >= :first)
              )
            SQL,
            ['hospitals' => $hospitalIds, 'first' => $firstDay, 'last' => $lastDay],
            ['hospitals' => ArrayParameterType::INTEGER],
        );

        return array_map(intval(...), $ids);
    }
}
