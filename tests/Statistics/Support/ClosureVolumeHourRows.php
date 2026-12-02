<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use App\Statistics\ClosureAnalytics\Infrastructure\Projection\ClosureVolumeHourStorage;
use Doctrine\DBAL\Connection;

/**
 * Writes test rows in the layout of the view `closure_volume_hour` (one row per metric) into the table that stores
 * them (ClosureVolumeHourStorage): the key columns once per population-hour, the other values in the metric's columns.
 */
final class ClosureVolumeHourRows
{
    private const array KEY = ['event_id', 'scope', 'hospital_id', 'speciality_id', 'department_id', 'bucket_start'];

    /**
     * @param array<string, scalar|null> $row a row of closure_volume_hour, with metric_kind
     */
    public static function insert(Connection $connection, array $row): void
    {
        $metric = (string) $row['metric_kind'];
        unset($row['metric_kind']);
        $columns = [];
        $values = [];
        $updates = [];
        foreach ($row as $name => $value) {
            $column = \in_array($name, self::KEY, true) ? $name : $metric.'_'.$name;
            $columns[] = $column;
            $values[$column] = $value;
            if (!\in_array($name, self::KEY, true)) {
                $updates[] = "{$column} = EXCLUDED.{$column}";
            }
        }
        $connection->executeStatement(
            'INSERT INTO '.ClosureVolumeHourStorage::TABLE.' ('.implode(', ', $columns).') VALUES (:'.implode(', :', $columns).')'
            .' ON CONFLICT (event_id, scope, speciality_id, department_id, bucket_start) DO UPDATE SET '.implode(', ', $updates),
            $values,
        );
    }
}
