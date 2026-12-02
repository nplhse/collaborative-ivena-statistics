<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Infrastructure\Projection;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeMetricKind;

/**
 * Storage of the closure volume projection.
 *
 * The rows are stored once per population-hour in `closure_volume_population_hour`, with the values of the five
 * metrics as columns (`<metric>_<column>`), instead of one row per metric: that needs about a third of the space.
 * The view `closure_volume_hour` turns them back into one row per metric with the columns of the former table, so
 * every reader keeps working unchanged. Writes go to the table, never to the view.
 *
 * Every value is stored per metric: only the key is shared. The grain stays unique per metric and hour, so the
 * conversion loses nothing. A metric without a row in an hour has NULL in all its columns and no row in the view.
 *
 * Migration Version20261202095607 creates the same table and view from its own copy of this layout.
 */
final class ClosureVolumeHourStorage
{
    public const string TABLE = 'closure_volume_population_hour';

    public const string VIEW = 'closure_volume_hour';

    /** Columns shared by the metrics of a population-hour: the key, with the hospital of the event. */
    private const array KEY = [
        'event_id' => 'BIGINT NOT NULL',
        'scope' => 'VARCHAR(16) NOT NULL',
        'hospital_id' => 'INT NOT NULL',
        'speciality_id' => 'INT NOT NULL',
        'department_id' => 'INT NOT NULL',
        'bucket_start' => 'TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL',
    ];

    /** Per-metric columns in the order of the former table; all nullable because a metric may lack an hour. */
    private const array VALUES = [
        'bucket_end' => 'TIMESTAMP(0) WITHOUT TIME ZONE',
        'in_closure' => 'BOOLEAN',
        'observed_area' => 'NUMERIC(14, 4)',
        'expected_area' => 'NUMERIC(14, 4)',
        'observed_hospital' => 'NUMERIC(14, 4)',
        'expected_hospital' => 'NUMERIC(14, 4)',
        'evaluable_seconds' => 'INT',
        'bucket_seconds' => 'INT',
        'reference_slot_count' => 'INT',
        'blocked_slot_count' => 'INT',
        'reference_assignment_count' => 'INT',
        'reference_mode' => 'VARCHAR(32)',
        'influenced' => 'BOOLEAN',
        'quality' => 'VARCHAR(32)',
        'closure_relevance' => 'VARCHAR(16)',
        'closed_department_count' => 'INT',
        'provisional' => 'BOOLEAN',
        'provisional_reason' => 'VARCHAR(32)',
        'reference_cutoff' => 'TIMESTAMP(0) WITHOUT TIME ZONE',
    ];

    private const array BOOLEANS = ['in_closure', 'influenced', 'provisional'];

    public static function createTableSql(string $table): string
    {
        $columns = [];
        foreach (self::KEY as $name => $type) {
            $columns[] = "    {$name} {$type}";
        }
        foreach (self::metrics() as $metric) {
            foreach (self::VALUES as $name => $type) {
                $columns[] = "    {$metric}_{$name} {$type} DEFAULT NULL";
            }
        }

        return "CREATE TABLE {$table} (\n".implode(",\n", $columns)."\n)";
    }

    /**
     * @return list<string> index statements; the index names carry the table name
     */
    public static function createIndexSql(string $table): array
    {
        return [
            "CREATE UNIQUE INDEX uniq_{$table}_grain ON {$table} (event_id, scope, speciality_id, department_id, bucket_start)",
            "CREATE INDEX idx_{$table}_population ON {$table} (hospital_id, scope, speciality_id, department_id, bucket_start)",
        ];
    }

    /**
     * Rows of `$source`, a table in the layout of the former closure_volume_hour, pivoted into the table layout.
     */
    public static function insertFromRowsSql(string $table, string $source): string
    {
        $key = implode(', ', array_keys(self::KEY));
        $targets = [$key];
        $selects = [$key];
        foreach (self::metrics() as $metric) {
            foreach (array_keys(self::VALUES) as $name) {
                $targets[] = "{$metric}_{$name}";
                $aggregate = \in_array($name, self::BOOLEANS, true) ? 'bool_or' : 'max';
                $selects[] = "{$aggregate}({$name}) FILTER (WHERE metric_kind = '{$metric}')";
            }
        }

        return "INSERT INTO {$table} (".implode(', ', $targets).")\nSELECT ".implode(",\n       ", $selects)
            ."\nFROM {$source}\nGROUP BY {$key}";
    }

    /**
     * One branch per metric, joined with UNION ALL: conditions on a column of the view (in_closure, metric_kind,
     * closure_relevance, …) reach the metric's own column in each branch, and a branch whose metric a query excludes
     * is skipped. A lateral VALUES list would unpack every metric of every row before filtering.
     */
    public static function createViewSql(): string
    {
        $branches = [];
        foreach (self::metrics() as $metric) {
            $columns = array_map(static fn (string $name): string => "p.{$metric}_{$name} AS {$name}", array_keys(self::VALUES));
            $branches[] = "SELECT p.event_id, p.scope, p.hospital_id, p.speciality_id, p.department_id, '{$metric}'::VARCHAR(16) AS metric_kind, p.bucket_start, "
                .implode(', ', $columns)
                .' FROM '.self::TABLE." p WHERE p.{$metric}_bucket_end IS NOT NULL";
        }

        return 'CREATE VIEW '.self::VIEW." AS\n".implode("\nUNION ALL\n", $branches);
    }

    /**
     * @return list<string>
     */
    private static function metrics(): array
    {
        return array_map(static fn (ClosureVolumeMetricKind $metric): string => $metric->value, ClosureVolumeMetricKind::cases());
    }
}
