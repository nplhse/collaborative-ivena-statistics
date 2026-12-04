<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Inserts rows straight into `allocation_stats_projection`, for query tests that only read the projection.
 * The calendar columns are derived from `created_at`; every other column can be overridden.
 */
trait InsertsProjectionRowsTrait
{
    private int $nextProjectionRowId = 1;

    /**
     * @param array<string, scalar|null> $values
     */
    protected function insertProjectionRow(string $createdAt, array $values = []): void
    {
        $at = new \DateTimeImmutable($createdAt);
        $minutes = \array_key_exists('transport_time_minutes', $values) ? $values['transport_time_minutes'] : 20;

        $row = $values + [
            'id' => $this->nextProjectionRowId++,
            'import_id' => 1,
            'hospital_id' => 1,
            'state_id' => 1,
            'dispatch_area_id' => 1,
            'speciality_id' => 1,
            'department_id' => 1,
            'assignment_id' => 1,
            'created_at' => $at->format('Y-m-d H:i:s'),
            'arrival_at' => $at->modify(sprintf('+%d minutes', (int) $minutes))->format('Y-m-d H:i:s'),
            'created_year' => (int) $at->format('Y'),
            'created_quarter' => intdiv((int) $at->format('n') - 1, 3) + 1,
            'created_month' => (int) $at->format('n'),
            'created_week' => (int) $at->format('W'),
            'created_day' => (int) $at->format('j'),
            'created_weekday' => (int) $at->format('N'),
            'created_hour' => (int) $at->format('G'),
            'day_time_bucket_code' => 1,
            'shift_bucket_code' => 1,
            'transport_time_minutes' => $minutes,
            'urgency_code' => 1,
        ];
        $types = array_map(static fn (mixed $value): ParameterType => \is_bool($value) ? ParameterType::BOOLEAN : ParameterType::STRING, $row);

        static::getContainer()->get(Connection::class)->insert('allocation_stats_projection', $row, $types);
    }
}
