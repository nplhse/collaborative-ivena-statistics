<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Query\Catalog;

use App\Allocation\Application\Explore\Catalog\CatalogComplementarySuppression;
use App\Allocation\Application\Explore\Catalog\CatalogDimensionKey;
use App\Shared\Infrastructure\Doctrine\TableWriteVersion;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The entries of a catalog dimension that hide their count, with the totals that could give them away (#2922): all
 * allocations, the entries of the containing dimension, and the indication groups.
 *
 * The rows per entry and hospital are cached until `allocation_stats_projection` changes, as in CatalogCoverageQuery;
 * the group members are read on every request, because they change without the projection. The rule is applied after
 * the cache, on every request.
 */
final readonly class CatalogHiddenEntriesQuery
{
    private const int CACHE_TTL_SECONDS = 86400;

    /** Raise when the shape of the cached rows changes. */
    private const string CACHE_KEY_VERSION = 'v1';

    public function __construct(
        private Connection $connection,
        private TableWriteVersion $tableWriteVersion,
        #[Autowire(service: 'cache.allocation.catalog_coverage')]
        private CacheInterface&CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * @return array<int, true> entry id => true for every entry that hides its count
     *
     * @throws Exception
     */
    public function forDimension(CatalogDimensionKey $dimension): array
    {
        $container = $dimension->containingDimension();
        $entries = [];
        $byContainer = [];
        $containersOf = [];
        foreach ($this->cachedRows($dimension, $container) as $row) {
            $entry = (int) $row['entry'];
            $hospitalId = (int) $row['hospital_id'];
            $entries[$entry][$hospitalId] = ($entries[$entry][$hospitalId] ?? 0) + (int) $row['count'];
            if (null !== $row['container']) {
                $byContainer[(int) $row['container']][$entry][$hospitalId] = (int) $row['count'];
                $containersOf[$entry][(int) $row['container']] = true;
            }
        }

        $totals = [];
        if ($dimension->coversAllAllocations()) {
            $totals[] = self::total($entries);
        }
        if ($container instanceof CatalogDimensionKey) {
            $hiddenContainers = $this->forDimension($container);
            foreach ($byContainer as $containerId => $parts) {
                if (!isset($hiddenContainers[$containerId])) {
                    $totals[] = self::containerTotal($parts, $containersOf);
                }
            }
        }
        if (CatalogDimensionKey::Indication === $dimension) {
            foreach ($this->groupMembers() as $members) {
                $totals[] = self::total(array_intersect_key($entries, array_flip($members)));
            }
        }

        return CatalogComplementarySuppression::hiddenEntries($entries, $totals);
    }

    /**
     * @param array<int, array<int, int>> $entries
     *
     * @return array{counts: array<int, int>, entries: list<int>}
     */
    private static function total(array $entries): array
    {
        $counts = [];
        foreach ($entries as $countsByHospital) {
            foreach ($countsByHospital as $hospitalId => $count) {
                $counts[$hospitalId] = ($counts[$hospitalId] ?? 0) + $count;
            }
        }

        return ['counts' => $counts, 'entries' => array_keys($entries)];
    }

    /**
     * A container holds all allocations of its parts; an entry lies within it only when all its allocations do.
     *
     * @param array<int, array<int, int>>  $parts        entry id => hospital id => allocations of the entry in this container
     * @param array<int, array<int, true>> $containersOf entry id => the containers its allocations lie in
     *
     * @return array{counts: array<int, int>, entries: list<int>}
     */
    private static function containerTotal(array $parts, array $containersOf): array
    {
        $total = self::total($parts);
        $total['entries'] = array_values(array_filter(
            $total['entries'],
            static fn (int $entry): bool => 1 === \count($containersOf[$entry]),
        ));

        return $total;
    }

    /**
     * @return list<array{entry: int|string, container: int|string|null, hospital_id: int|string, count: int|string}>
     *
     * @throws Exception
     */
    private function cachedRows(CatalogDimensionKey $dimension, ?CatalogDimensionKey $container): array
    {
        $key = 'catalog_hidden_entries.'.hash('xxh128', serialize([
            self::CACHE_KEY_VERSION,
            $this->tableWriteVersion->of(['allocation_stats_projection']),
            $dimension->value,
        ]));

        return $this->cache->get($key, function (ItemInterface $item) use ($dimension, $container): array {
            $item->expiresAfter(self::CACHE_TTL_SECONDS);

            return $this->fetchRows($dimension, $container);
        });
    }

    /**
     * @return list<array{entry: int|string, container: int|string|null, hospital_id: int|string, count: int|string}>
     *
     * @throws Exception
     */
    private function fetchRows(CatalogDimensionKey $dimension, ?CatalogDimensionKey $container): array
    {
        $column = $dimension->projectionColumn();
        $containerColumn = $container?->projectionColumn() ?? 'NULL::int';
        $sql = <<<SQL
SELECT {$column} AS entry, {$containerColumn} AS container, hospital_id, COUNT(*)::int AS count
FROM allocation_stats_projection
WHERE {$column} IS NOT NULL
GROUP BY 1, 2, 3
ORDER BY 1, 2, 3
SQL;

        /** @var list<array{entry: int|string, container: int|string|null, hospital_id: int|string, count: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative($sql);

        return $rows;
    }

    /**
     * @return list<list<int>> the member indications of each group
     *
     * @throws Exception
     */
    private function groupMembers(): array
    {
        $members = [];
        foreach ($this->connection->fetchAllAssociative('SELECT indication_group_id, indication_normalized_id FROM indication_group_indication_normalized ORDER BY 1, 2') as $row) {
            $members[(int) $row['indication_group_id']][] = (int) $row['indication_normalized_id'];
        }

        return array_values($members);
    }
}
