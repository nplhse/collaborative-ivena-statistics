<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Query\Privacy;

use App\Statistics\Application\Contract\ScopeCasesPerHospitalReaderInterface;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Infrastructure\Query\ProjectionResultCache;
use Doctrine\DBAL\Connection;

/**
 * Cases per state, dispatch area or cohort codes and hospital on `allocation_stats_projection` (#1857). One grouped
 * query per level; the caller applies the comparison rule per scope.
 *
 * Every level groups all projection rows since `$from` on each page that offers a scope choice, so the results are
 * cached until the projection changes (#581); `$from` is keyed by the first projection row since then.
 */
final readonly class ScopeCasesPerHospitalQuery implements ScopeCasesPerHospitalReaderInterface
{
    public function __construct(
        private Connection $connection,
        private ProjectionResultCache $cache,
    ) {
    }

    #[\Override]
    public function byState(\DateTimeImmutable $from): array
    {
        return $this->cache->get('scope_cases.state', $this->grouped(...), ['state_id', new StatisticsPeriodBounds($from)]);
    }

    #[\Override]
    public function byDispatchArea(\DateTimeImmutable $from): array
    {
        return $this->cache->get('scope_cases.dispatch_area', $this->grouped(...), ['dispatch_area_id', new StatisticsPeriodBounds($from)]);
    }

    #[\Override]
    public function byLocationAndTier(\DateTimeImmutable $from): array
    {
        return $this->cache->get('scope_cases.location_tier', $this->groupedByLocationAndTier(...), [new StatisticsPeriodBounds($from)]);
    }

    /**
     * @return list<array{location: int, tier: int, hospital: int, cases: int}>
     */
    private function groupedByLocationAndTier(StatisticsPeriodBounds $since): array
    {
        $rows = $this->connection->fetchAllNumeric(
            'SELECT hospital_location_code, hospital_tier_code, hospital_id, COUNT(*)
             FROM allocation_stats_projection
             WHERE created_at >= :from AND hospital_location_code IS NOT NULL AND hospital_tier_code IS NOT NULL
             GROUP BY hospital_location_code, hospital_tier_code, hospital_id',
            ['from' => $since->from?->format('Y-m-d H:i:s')],
        );

        return array_map(
            static fn (array $row): array => [
                'location' => (int) ($row[0] ?? 0),
                'tier' => (int) ($row[1] ?? 0),
                'hospital' => (int) ($row[2] ?? 0),
                'cases' => (int) ($row[3] ?? 0),
            ],
            $rows,
        );
    }

    /**
     * @param 'state_id'|'dispatch_area_id' $column
     *
     * @return array<int, array<int, int>>
     */
    private function grouped(string $column, StatisticsPeriodBounds $since): array
    {
        $rows = $this->connection->fetchAllNumeric(
            sprintf(
                'SELECT %1$s, hospital_id, COUNT(*) FROM allocation_stats_projection WHERE created_at >= :from GROUP BY %1$s, hospital_id',
                $column,
            ),
            ['from' => $since->from?->format('Y-m-d H:i:s')],
        );

        $cases = [];
        foreach ($rows as $row) {
            $cases[(int) ($row[0] ?? 0)][(int) ($row[1] ?? 0)] = (int) ($row[2] ?? 0);
        }

        return $cases;
    }
}
