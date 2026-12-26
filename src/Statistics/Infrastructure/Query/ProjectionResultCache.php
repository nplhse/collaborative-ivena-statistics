<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query;

use App\Shared\Infrastructure\Doctrine\TableWriteVersion;
use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Caches results of expensive aggregate queries over `allocation_stats_projection` until the projection changes
 * (#1196).
 *
 * Every key contains the write version of the projection ({@see TableWriteVersion}): any insert, update, delete or
 * truncate of the table, by a rebuild, an import cleanup or plain SQL, leads to new keys, so a cached result never
 * outlives the rows it was computed from (apart from the few seconds PostgreSQL may take to publish another
 * connection's writes). Old entries expire after the TTL.
 *
 * Periods of the statistics end at "now" to the second, so their bounds are no key on their own. A period selects
 * exactly the projection rows between its first and its last row (`created_at`), so two periods with the same first
 * and last row select the same rows; {@see periodKey()} keys a period by those two rows instead of its bounds.
 */
final readonly class ProjectionResultCache
{
    /**
     * 90 days (#3205): longer than the usual time between two imports, so a result stays until the projection changes.
     * Bounds the space of entries of older versions, and covers a reset of the table's counters.
     */
    private const int TTL_SECONDS = 90 * 86400;

    /** Raise when the shape of a cached result changes, so a running release does not read old entries. */
    private const string KEY_VERSION = 'v2';

    public function __construct(
        private Connection $connection,
        private TableWriteVersion $tableWriteVersion,
        #[Autowire(service: 'cache.statistics.projection_results')]
        private CacheInterface&CacheItemPoolInterface $cache,
        private ?OperationalMetrics $metrics = null,
    ) {
    }

    /**
     * The arguments are the key and are passed to the computation, so a computation given as a method of the query
     * (`$this->compute(...)`) cannot use a parameter that is missing in the key. A closure that captures variables
     * loses this protection.
     *
     * @param list<mixed>  $arguments everything the result depends on besides the rows of the tables; must serialize.
     *                                Pass a period as StatisticsPeriodBounds, so that its rows are the key
     *                                ({@see periodKey()}) and not its bounds
     * @param list<string> $alsoReads further tables the query reads (for example `hospital`), whose writes also make
     *                                new keys (#2346)
     */
    public function get(string $name, \Closure $compute, array $arguments, array $alsoReads = []): mixed
    {
        $key = $name.'.'.hash('xxh128', serialize([
            self::KEY_VERSION,
            $this->tableWriteVersion->of(['allocation_stats_projection', ...$alsoReads]),
            array_map(fn (mixed $argument): mixed => $argument instanceof StatisticsPeriodBounds ? $this->periodKey($argument) : $argument, $arguments),
        ]));

        $miss = false;
        $result = $this->cache->get($key, static function (ItemInterface $item) use ($compute, $arguments, &$miss): mixed {
            $item->expiresAfter(self::TTL_SECONDS);
            $miss = true;

            return $compute(...$arguments);
        });
        // Hit rate per query (#974): the part of the name before the first dot, e.g. `scope_cases`.
        $this->metrics?->count(MetricCatalog::STATISTICS_PROJECTION_CACHE, [
            'query' => explode('.', $name, 2)[0],
            'result' => $miss ? 'miss' : 'hit',
        ]);

        return $result;
    }

    /**
     * The first and the last `created_at` of the projection rows in `[from, toExclusive)`, or `empty` when the period
     * has no rows. Two index lookups on `idx_asp_created_at`.
     */
    private function periodKey(StatisticsPeriodBounds $period): string
    {
        $conditions = [];
        $params = [];
        $types = [];
        if ($period->from instanceof \DateTimeImmutable) {
            $conditions[] = 'created_at >= :from';
            $params['from'] = $period->from->format('Y-m-d H:i:s');
            $types['from'] = Types::STRING;
        }
        if ($period->toExclusive instanceof \DateTimeImmutable) {
            $conditions[] = 'created_at < :to_exclusive';
            $params['to_exclusive'] = $period->toExclusive->format('Y-m-d H:i:s');
            $types['to_exclusive'] = Types::STRING;
        }
        $where = [] === $conditions ? 'TRUE' : implode(' AND ', $conditions);

        $row = $this->connection->fetchAssociative(<<<SQL
SELECT
    (SELECT MIN(created_at) FROM allocation_stats_projection WHERE {$where}) AS first_at,
    (SELECT MAX(created_at) FROM allocation_stats_projection WHERE {$where}) AS last_at
SQL, $params, $types);
        $first = false === $row ? null : $row['first_at'];
        $last = false === $row ? null : $row['last_at'];

        return null === $first || null === $last ? 'empty' : (string) $first.'..'.(string) $last;
    }
}
