<?php

declare(strict_types=1);

namespace App\Statistics\GeographicMap\Infrastructure\Query;

use App\Statistics\Application\Mapping\AllocationStatsHospitalLocationProjectionCode;
use App\Statistics\Application\Mapping\AllocationStatsHospitalTierProjectionCode;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The hospitals that can be a destination in a scope, read from `hospital` only (#2516): participating hospitals with
 * coordinates, optionally limited to the hospitals of the scope. Period, drawer filter and cases play no part, so a
 * pin drawn from this list does not tell whether the hospital had cases in the current selection.
 */
final readonly class GeographicDestinationCandidateQuery
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @param list<int>|null $hospitalIds the hospitals of the scope, or null for every participating hospital
     *
     * @return list<GeographicDestinationHospitalRow> case counts are 0: the rows carry no figures
     */
    public function fetch(?array $hospitalIds): array
    {
        if ([] === $hospitalIds) {
            return [];
        }

        $sql = 'SELECT id, name, latitude, longitude, tier, location, dispatch_area_id FROM hospital
WHERE is_participating = true AND latitude IS NOT NULL AND longitude IS NOT NULL';
        $params = [];
        $types = [];
        if (null !== $hospitalIds) {
            $sql .= ' AND id IN (:hospital_ids)';
            $params['hospital_ids'] = $hospitalIds;
            $types['hospital_ids'] = ArrayParameterType::INTEGER;
        }

        return array_map(
            static fn (array $row): GeographicDestinationHospitalRow => new GeographicDestinationHospitalRow(
                (int) $row['id'],
                (string) $row['name'],
                (float) $row['latitude'],
                (float) $row['longitude'],
                0,
                AllocationStatsHospitalTierProjectionCode::tryFromTierDbValue($row['tier'])?->value,
                AllocationStatsHospitalLocationProjectionCode::tryFromLocationDbValue($row['location'])?->value,
                null !== $row['dispatch_area_id'] ? (int) $row['dispatch_area_id'] : null,
            ),
            $this->connection->fetchAllAssociative($sql.' ORDER BY name, id', $params, $types),
        );
    }
}
