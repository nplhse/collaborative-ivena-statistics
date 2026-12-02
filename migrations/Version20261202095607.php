<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stores the closure volume projection once per population-hour with the five metrics as columns (#2110).
 *
 * `closure_volume_hour` held one row per metric and hour and had become the largest table. Its rows move into
 * `closure_volume_population_hour` (all values per metric, only the key shared), and `closure_volume_hour` becomes a
 * view with the former columns, so readers do not change. The layout is a copy of ClosureVolumeHourStorage at this
 * version; the migration must not follow later changes of that class.
 *
 * Space: the new table needs about a third of the old one. During the migration both exist; the old one is dropped
 * at the end.
 */
final class Version20261202095607 extends AbstractMigration
{
    private const array METRICS = ['emergency', 'inpatient', 'outpatient', 'resus', 'cathlab'];

    private const array KEY = [
        'event_id' => 'BIGINT NOT NULL',
        'scope' => 'VARCHAR(16) NOT NULL',
        'hospital_id' => 'INT NOT NULL',
        'speciality_id' => 'INT NOT NULL',
        'department_id' => 'INT NOT NULL',
        'bucket_start' => 'TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL',
    ];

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

    /** Former table without its surrogate id, which no reader uses. */
    private const array ROW_COLUMNS = [
        'event_id' => 'BIGINT NOT NULL',
        'scope' => 'VARCHAR(16) NOT NULL',
        'hospital_id' => 'INT NOT NULL',
        'speciality_id' => 'INT NOT NULL',
        'department_id' => 'INT NOT NULL',
        'metric_kind' => 'VARCHAR(16) NOT NULL',
        'bucket_start' => 'TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL',
        'bucket_end' => 'TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL',
        'in_closure' => 'BOOLEAN NOT NULL',
        'observed_area' => 'NUMERIC(14, 4) DEFAULT NULL',
        'expected_area' => 'NUMERIC(14, 4) DEFAULT NULL',
        'observed_hospital' => 'NUMERIC(14, 4) DEFAULT NULL',
        'expected_hospital' => 'NUMERIC(14, 4) DEFAULT NULL',
        'evaluable_seconds' => 'INT NOT NULL',
        'bucket_seconds' => 'INT NOT NULL',
        'reference_slot_count' => 'INT NOT NULL',
        'blocked_slot_count' => 'INT NOT NULL',
        'reference_assignment_count' => 'INT NOT NULL',
        'reference_mode' => 'VARCHAR(32) NOT NULL',
        'influenced' => 'BOOLEAN NOT NULL',
        'quality' => 'VARCHAR(32) NOT NULL',
        'closure_relevance' => 'VARCHAR(16) NOT NULL',
        'closed_department_count' => 'INT NOT NULL',
        'provisional' => 'BOOLEAN NOT NULL',
        'provisional_reason' => 'VARCHAR(32) DEFAULT NULL',
        'reference_cutoff' => 'TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL',
    ];

    public function getDescription(): string
    {
        return 'Store closure volume hours once per population-hour with the metrics as columns; closure_volume_hour becomes a view.';
    }

    public function up(Schema $schema): void
    {
        $columns = [];
        foreach (self::KEY as $name => $type) {
            $columns[] = "{$name} {$type}";
        }
        foreach (self::METRICS as $metric) {
            foreach (self::VALUES as $name => $type) {
                $columns[] = "{$metric}_{$name} {$type} DEFAULT NULL";
            }
        }
        $this->addSql('CREATE TABLE closure_volume_population_hour ('.implode(', ', $columns).')');

        $key = implode(', ', array_keys(self::KEY));
        $targets = [$key];
        $selects = [$key];
        foreach (self::METRICS as $metric) {
            foreach (array_keys(self::VALUES) as $name) {
                $targets[] = "{$metric}_{$name}";
                $aggregate = \in_array($name, self::BOOLEANS, true) ? 'bool_or' : 'max';
                $selects[] = "{$aggregate}({$name}) FILTER (WHERE metric_kind = '{$metric}')";
            }
        }
        $this->addSql('INSERT INTO closure_volume_population_hour ('.implode(', ', $targets).') SELECT '.implode(', ', $selects)
            .' FROM closure_volume_hour GROUP BY '.$key);

        $this->addSql('CREATE UNIQUE INDEX uniq_closure_volume_population_hour_grain ON closure_volume_population_hour (event_id, scope, speciality_id, department_id, bucket_start)');
        $this->addSql('CREATE INDEX idx_closure_volume_population_hour_population ON closure_volume_population_hour (hospital_id, scope, speciality_id, department_id, bucket_start)');
        $this->addSql('DROP TABLE closure_volume_hour');
        $this->addSql($this->viewSql());
        $this->addSql('ANALYZE closure_volume_population_hour');
    }

    public function down(Schema $schema): void
    {
        $columns = [];
        foreach (self::ROW_COLUMNS as $name => $type) {
            $columns[] = "{$name} {$type}";
        }
        $this->addSql('CREATE TABLE closure_volume_hour_restore (id BIGINT GENERATED BY DEFAULT AS IDENTITY NOT NULL, '.implode(', ', $columns).', PRIMARY KEY (id))');
        $names = implode(', ', array_keys(self::ROW_COLUMNS));
        $this->addSql("INSERT INTO closure_volume_hour_restore ({$names}) SELECT {$names} FROM closure_volume_hour");
        $this->addSql('DROP VIEW closure_volume_hour');
        $this->addSql('DROP TABLE closure_volume_population_hour');
        $this->addSql('ALTER TABLE closure_volume_hour_restore RENAME TO closure_volume_hour');
        $this->addSql('ALTER INDEX closure_volume_hour_restore_pkey RENAME TO closure_volume_hour_build_pkey');
        $this->addSql('CREATE UNIQUE INDEX uniq_closure_volume_hour_grain ON closure_volume_hour (event_id, scope, speciality_id, department_id, metric_kind, bucket_start)');
        $this->addSql('CREATE INDEX idx_closure_volume_hour_population ON closure_volume_hour (hospital_id, scope, speciality_id, department_id, metric_kind, bucket_start)');
        $this->addSql('CREATE INDEX idx_closure_volume_hour_event ON closure_volume_hour (event_id, scope, metric_kind, in_closure, bucket_start)');
    }

    /**
     * One branch per metric joined with UNION ALL, so conditions on the view reach each metric's own columns.
     */
    private function viewSql(): string
    {
        $branches = [];
        foreach (self::METRICS as $metric) {
            $columns = array_map(static fn (string $name): string => "p.{$metric}_{$name} AS {$name}", array_keys(self::VALUES));
            $branches[] = "SELECT p.event_id, p.scope, p.hospital_id, p.speciality_id, p.department_id, '{$metric}'::VARCHAR(16) AS metric_kind, p.bucket_start, "
                .implode(', ', $columns)
                ." FROM closure_volume_population_hour p WHERE p.{$metric}_bucket_end IS NOT NULL";
        }

        return 'CREATE VIEW closure_volume_hour AS '.implode(' UNION ALL ', $branches);
    }
}
