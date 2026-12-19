<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\Catalog;

use App\Allocation\Application\DTO\CatalogCoverage;
use App\Allocation\Application\Explore\Catalog\CatalogDimensionKey;
use App\Allocation\Application\Explore\Catalog\CatalogPrivacyPolicy;
use App\Shared\Infrastructure\Doctrine\TableWriteVersion;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Aggregates visible allocation coverage for a catalog reference object.
 *
 * The raw rows are cached until `allocation_stats_projection` changes (#1196): the key contains the table's write
 * version ({@see TableWriteVersion}), so every write to the projection leads to new keys. Privacy rules and the
 * current year are applied after the cache, on every request.
 */
final readonly class CatalogCoverageQuery
{
    /** Bounds the life of entries whose version cannot change any more, and covers a reset of the table's counters. */
    private const int CACHE_TTL_SECONDS = 86400;

    /** Raise when the shape of the cached rows changes. */
    private const string CACHE_KEY_VERSION = 'v2';

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
        private TableWriteVersion $tableWriteVersion,
        #[Autowire(service: 'cache.allocation.catalog_coverage')]
        private CacheInterface&CacheItemPoolInterface $cache,
    ) {
    }

    public function forDimension(CatalogDimensionKey $dimension, int $entityId): CatalogCoverage
    {
        try {
            [$summary, $total, $years] = $this->cachedRows(
                ['dimension', $dimension->value, $entityId],
                fn (): array => [$this->fetchSummary($dimension, $entityId), $this->fetchTotalAllocations(), $this->fetchYears($dimension, $entityId)],
            );
        } catch (Exception) {
            return CatalogCoverage::empty();
        }

        return $this->buildCoverage($summary, $total, $this->mapYearRows($years));
    }

    /**
     * Aggregates coverage across member indications (e.g. IndicationGroup).
     *
     * @param list<int> $indicationIds
     */
    public function forIndicationIds(array $indicationIds): CatalogCoverage
    {
        if ([] === $indicationIds) {
            return CatalogCoverage::empty();
        }

        try {
            [$summary, $total, $years] = $this->cachedRows(
                ['indications', $indicationIds],
                fn (): array => [$this->fetchSummaryForIndicationIds($indicationIds), $this->fetchTotalAllocations(), $this->fetchYearsForIndicationIds($indicationIds)],
            );
        } catch (Exception) {
            return CatalogCoverage::empty();
        }

        return $this->buildCoverage($summary, $total, $this->mapYearRows($years));
    }

    /**
     * Hospital coverage: allocation volumes (totals, yearly counts, share) require
     * hospital View permission. Without it, only period and year presence remain.
     */
    public function forHospital(int $hospitalId, bool $revealSensitiveMetrics): CatalogCoverage
    {
        try {
            [$summary, $total, $years] = $this->cachedRows(
                ['dimension', CatalogDimensionKey::Hospital->value, $hospitalId],
                fn (): array => [$this->fetchSummary(CatalogDimensionKey::Hospital, $hospitalId), $this->fetchTotalAllocations(), $this->fetchYears(CatalogDimensionKey::Hospital, $hospitalId)],
            );
        } catch (Exception) {
            return CatalogCoverage::empty();
        }

        $allocationCount = (int) $summary['allocation_count'];
        if ($allocationCount <= 0) {
            return CatalogCoverage::empty();
        }

        // The hospital page describes one hospital on purpose (View permission): no small-cell rule for its years.
        $countsByYear = $this->countsByYear($years);
        $years = array_map(
            static fn (int $year, array $countsByHospital): array => ['year' => $year, 'count' => (int) array_sum($countsByHospital), 'hidden' => false],
            array_keys($countsByYear),
            array_values($countsByYear),
        );

        if (!$revealSensitiveMetrics) {
            // Keep year presence for the heatmap, but drop all volume from the DTO.
            $years = array_map(
                static fn (array $row): array => [
                    'year' => $row['year'],
                    'count' => $row['count'] > 0 ? 1 : 0,
                    'hidden' => false,
                ],
                $years,
            );

            return new CatalogCoverage(
                allocationCount: 0,
                totalAllocationCount: 0,
                hospitalCount: 0,
                dispatchAreaCount: 0,
                stateCount: 0,
                firstAt: $this->parseDateTime($summary['first_at']),
                lastAt: $this->parseDateTime($summary['last_at']),
                years: $years,
                suppressed: false,
                revealSensitiveMetrics: false,
                currentYear: $this->currentYear(),
            );
        }

        return new CatalogCoverage(
            allocationCount: $allocationCount,
            totalAllocationCount: $total,
            hospitalCount: 1,
            dispatchAreaCount: (int) $summary['dispatch_area_count'],
            stateCount: (int) $summary['state_count'],
            firstAt: $this->parseDateTime($summary['first_at']),
            lastAt: $this->parseDateTime($summary['last_at']),
            years: $years,
            suppressed: false,
            revealSensitiveMetrics: true,
            currentYear: $this->currentYear(),
        );
    }

    /**
     * @param array{
     *     allocation_count: int|string|null,
     *     hospital_count: int|string|null,
     *     largest_hospital_count?: int|string|null,
     *     dispatch_area_count: int|string|null,
     *     state_count: int|string|null,
     *     first_at: string|\DateTimeInterface|null,
     *     last_at: string|\DateTimeInterface|null
     * } $summary
     * @param list<array{year: int, count: int, hidden: bool}> $years
     */
    private function buildCoverage(array $summary, int $total, array $years): CatalogCoverage
    {
        $allocationCount = (int) $summary['allocation_count'];
        $suppressed = CatalogPrivacyPolicy::isSuppressed(
            $allocationCount,
            (int) $summary['hospital_count'],
            (int) ($summary['largest_hospital_count'] ?? 0),
        );

        $firstAt = $this->parseDateTime($summary['first_at']);
        $lastAt = $this->parseDateTime($summary['last_at']);

        if ($suppressed) {
            return new CatalogCoverage(
                allocationCount: $allocationCount,
                totalAllocationCount: $total,
                hospitalCount: 0,
                dispatchAreaCount: 0,
                stateCount: 0,
                firstAt: null,
                lastAt: null,
                years: [],
                suppressed: true,
            );
        }

        return new CatalogCoverage(
            allocationCount: $allocationCount,
            totalAllocationCount: $total,
            hospitalCount: (int) $summary['hospital_count'],
            dispatchAreaCount: (int) $summary['dispatch_area_count'],
            stateCount: (int) $summary['state_count'],
            firstAt: $firstAt,
            lastAt: $lastAt,
            years: $years,
            suppressed: false,
            currentYear: $this->currentYear(),
        );
    }

    private function currentYear(): int
    {
        return (int) $this->clock->now()->format('Y');
    }

    /**
     * @template TRows of array
     *
     * @param list<mixed>       $keyParts
     * @param \Closure(): TRows $fetch
     *
     * @return TRows
     */
    private function cachedRows(array $keyParts, \Closure $fetch): array
    {
        $key = 'catalog_coverage.'.hash('xxh128', serialize([
            self::CACHE_KEY_VERSION,
            $this->tableWriteVersion->of(['allocation_stats_projection']),
            $keyParts,
        ]));

        return $this->cache->get($key, static function (ItemInterface $item) use ($fetch): array {
            $item->expiresAfter(self::CACHE_TTL_SECONDS);

            return $fetch();
        });
    }

    /**
     * @return array{
     *     allocation_count: int|string|null,
     *     hospital_count: int|string|null,
     *     largest_hospital_count?: int|string|null,
     *     dispatch_area_count: int|string|null,
     *     state_count: int|string|null,
     *     first_at: string|\DateTimeInterface|null,
     *     last_at: string|\DateTimeInterface|null
     * }
     */
    private function fetchSummary(CatalogDimensionKey $dimension, int $entityId): array
    {
        $column = $dimension->projectionColumn();
        $sql = <<<SQL
SELECT
    COUNT(*)::int AS allocation_count,
    COUNT(DISTINCT hospital_id)::int AS hospital_count,
    COUNT(DISTINCT dispatch_area_id)::int AS dispatch_area_count,
    COUNT(DISTINCT state_id)::int AS state_count,
    MIN(created_at) AS first_at,
    MAX(created_at) AS last_at,
    (SELECT MAX(c) FROM (SELECT COUNT(*) AS c FROM allocation_stats_projection WHERE {$column} = :entityId GROUP BY hospital_id) h)::int AS largest_hospital_count
FROM allocation_stats_projection
WHERE {$column} = :entityId
SQL;

        /** @var array{
         *     allocation_count: int|string|null,
         *     hospital_count: int|string|null,
         *     largest_hospital_count?: int|string|null,
         *     dispatch_area_count: int|string|null,
         *     state_count: int|string|null,
         *     first_at: string|\DateTimeInterface|null,
         *     last_at: string|\DateTimeInterface|null
         * }|false $row
         */
        $row = $this->connection->fetchAssociative($sql, ['entityId' => $entityId]);

        if (false === $row) {
            return [
                'allocation_count' => 0,
                'hospital_count' => 0,
                'dispatch_area_count' => 0,
                'state_count' => 0,
                'first_at' => null,
                'last_at' => null,
            ];
        }

        return $row;
    }

    /**
     * @param list<int> $indicationIds
     *
     * @return array{
     *     allocation_count: int|string|null,
     *     hospital_count: int|string|null,
     *     largest_hospital_count?: int|string|null,
     *     dispatch_area_count: int|string|null,
     *     state_count: int|string|null,
     *     first_at: string|\DateTimeInterface|null,
     *     last_at: string|\DateTimeInterface|null
     * }
     */
    private function fetchSummaryForIndicationIds(array $indicationIds): array
    {
        $sql = <<<'SQL'
SELECT
    COUNT(*)::int AS allocation_count,
    COUNT(DISTINCT hospital_id)::int AS hospital_count,
    COUNT(DISTINCT dispatch_area_id)::int AS dispatch_area_count,
    COUNT(DISTINCT state_id)::int AS state_count,
    MIN(created_at) AS first_at,
    MAX(created_at) AS last_at,
    (SELECT MAX(c) FROM (SELECT COUNT(*) AS c FROM allocation_stats_projection WHERE indication_normalized_id IN (:indicationIds) GROUP BY hospital_id) h)::int AS largest_hospital_count
FROM allocation_stats_projection
WHERE indication_normalized_id IN (:indicationIds)
SQL;

        /** @var array{
         *     allocation_count: int|string|null,
         *     hospital_count: int|string|null,
         *     largest_hospital_count?: int|string|null,
         *     dispatch_area_count: int|string|null,
         *     state_count: int|string|null,
         *     first_at: string|\DateTimeInterface|null,
         *     last_at: string|\DateTimeInterface|null
         * }|false $row
         */
        $row = $this->connection->fetchAssociative(
            $sql,
            ['indicationIds' => $indicationIds],
            ['indicationIds' => ArrayParameterType::INTEGER],
        );

        if (false === $row) {
            return [
                'allocation_count' => 0,
                'hospital_count' => 0,
                'dispatch_area_count' => 0,
                'state_count' => 0,
                'first_at' => null,
                'last_at' => null,
            ];
        }

        return $row;
    }

    private function fetchTotalAllocations(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*)::int FROM allocation_stats_projection');
    }

    /**
     * @return list<array{year: int|string, hospital_id: int|string, count: int|string}> counts per year and hospital
     */
    private function fetchYears(CatalogDimensionKey $dimension, int $entityId): array
    {
        $column = $dimension->projectionColumn();
        $sql = <<<SQL
SELECT created_year AS year, hospital_id, COUNT(*)::int AS count
FROM allocation_stats_projection
WHERE {$column} = :entityId
  AND created_year IS NOT NULL
GROUP BY created_year, hospital_id
ORDER BY created_year ASC, hospital_id ASC
SQL;

        /** @var list<array{year: int|string, hospital_id: int|string, count: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative($sql, ['entityId' => $entityId]);

        return $rows;
    }

    /**
     * @param list<int> $indicationIds
     *
     * @return list<array{year: int|string, hospital_id: int|string, count: int|string}> counts per year and hospital
     */
    private function fetchYearsForIndicationIds(array $indicationIds): array
    {
        $sql = <<<'SQL'
SELECT created_year AS year, hospital_id, COUNT(*)::int AS count
FROM allocation_stats_projection
WHERE indication_normalized_id IN (:indicationIds)
  AND created_year IS NOT NULL
GROUP BY created_year, hospital_id
ORDER BY created_year ASC, hospital_id ASC
SQL;

        /** @var list<array{year: int|string, hospital_id: int|string, count: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            $sql,
            ['indicationIds' => $indicationIds],
            ['indicationIds' => ArrayParameterType::INTEGER],
        );

        return $rows;
    }

    /**
     * A year with too few cases or hospitals, or one dominating hospital, keeps its presence but not its count (#1860).
     *
     * The years add up to the shown total, so the hidden years together are the total minus the shown years. They are
     * checked as one cell, with their hospitals united; while they fail the rule, the smallest shown year is hidden as
     * well (#2796, as #2517 for top lists).
     *
     * @param list<array{year: int|string, hospital_id: int|string, count: int|string}> $rows
     *
     * @return list<array{year: int, count: int, hidden: bool}>
     */
    private function mapYearRows(array $rows): array
    {
        $countsByYear = $this->countsByYear($rows);
        $hidden = array_filter(
            $countsByYear,
            $this->isSuppressed(...),
        );

        while ([] !== $hidden) {
            $combined = [];
            foreach ($hidden as $counts) {
                foreach ($counts as $hospitalId => $count) {
                    $combined[$hospitalId] = ($combined[$hospitalId] ?? 0) + $count;
                }
            }
            if (!$this->isSuppressed($combined)) {
                break;
            }

            $shown = array_diff_key($countsByYear, $hidden);
            if ([] === $shown) {
                break;
            }
            $sums = array_map(static fn (array $counts): int => (int) array_sum($counts), $shown);
            $smallest = array_keys($sums, min($sums), true)[0];
            $hidden[$smallest] = $countsByYear[$smallest];
        }

        $years = [];
        foreach ($countsByYear as $year => $counts) {
            $years[] = ['year' => $year, 'count' => (int) array_sum($counts), 'hidden' => isset($hidden[$year])];
        }

        return $years;
    }

    /**
     * @param array<int, int> $countsByHospital
     */
    private function isSuppressed(array $countsByHospital): bool
    {
        return CatalogPrivacyPolicy::isSuppressed(
            (int) array_sum($countsByHospital),
            \count($countsByHospital),
            [] === $countsByHospital ? 0 : max($countsByHospital),
        );
    }

    /**
     * @param list<array{year: int|string, hospital_id: int|string, count: int|string}> $rows
     *
     * @return array<int, array<int, int>> year => hospital id => allocations
     */
    private function countsByYear(array $rows): array
    {
        $countsByYear = [];
        foreach ($rows as $row) {
            $countsByYear[(int) $row['year']][(int) $row['hospital_id']] = (int) $row['count'];
        }
        ksort($countsByYear);

        return $countsByYear;
    }

    private function parseDateTime(mixed $value): ?\DateTimeImmutable
    {
        if (null === $value || '' === $value) {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }

        try {
            return new \DateTimeImmutable((string) $value);
        } catch (\Exception) {
            return null;
        }
    }
}
