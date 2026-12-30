<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use Doctrine\DBAL\Connection;

/**
 * Writes one hour of one metric into the closure volume tables (ClosureVolumeHourStorage). Several calls may fill the same population or the same hour of different metrics.
 *
 * The expected volume is not stored but follows from the reference: `expected_area` is turned into assignments on
 * {@see self::SLOTS} reference slots, so it must be a multiple of one assignment on these slots.
 */
final class ClosureVolumeHourRows
{
    private const int SLOTS = 8;

    private const array METRIC_BITS = ['emergency' => 1, 'inpatient' => 2, 'outpatient' => 4, 'resus' => 8, 'cathlab' => 16];

    /**
     * @param array{
     *     event_id: int, scope: string, hospital_id: int, speciality_id: int, department_id: int, metric_kind: string,
     *     bucket_start: string, bucket_end: string, in_closure: bool, observed_area: float|null, expected_area: float|null,
     *     bucket_seconds?: int, reference_cutoff: string
     * } $row an `expected_area` of null means an insufficient reference
     */
    public static function insert(Connection $connection, array $row): void
    {
        $metric = $row['metric_kind'];
        $bit = self::METRIC_BITS[$metric];
        $seconds = $row['bucket_seconds'] ?? 3600;
        $assignments = ($row['expected_area'] ?? 0.0) * self::SLOTS * 3600 / $seconds;
        if (floor($assignments) !== $assignments) {
            throw new \InvalidArgumentException(\sprintf('No whole number of assignments gives the expected volume %s.', $row['expected_area']));
        }

        $populationId = $connection->fetchOne(<<<SQL
            INSERT INTO closure_volume_population (event_id, scope, hospital_id, speciality_id, department_id, {$metric}_closure_relevance, {$metric}_closed_department_count, {$metric}_reference_cutoff)
            VALUES (:event_id, :scope, :hospital_id, :speciality_id, :department_id, 'closed', 1, :cutoff)
            ON CONFLICT (event_id, scope, speciality_id, department_id)
            DO UPDATE SET {$metric}_closure_relevance = 'closed', {$metric}_closed_department_count = 1, {$metric}_reference_cutoff = :cutoff
            RETURNING id
            SQL, [
            'event_id' => $row['event_id'],
            'scope' => $row['scope'],
            'hospital_id' => $row['hospital_id'],
            'speciality_id' => $row['speciality_id'],
            'department_id' => $row['department_id'],
            'cutoff' => $row['reference_cutoff'],
        ]);
        $connection->executeStatement(<<<SQL
            INSERT INTO closure_volume_population_hour AS h (population_id, bucket_start, wall_seconds, bucket_seconds, in_closure, influenced, weekday_reference, day_time_reference,
                {$metric}_observed_area, {$metric}_reference_assignment_count, {$metric}_reference_slot_count, {$metric}_blocked_slot_count)
            VALUES (:population, :start, EXTRACT(EPOCH FROM CAST(:end AS timestamp) - CAST(:start AS timestamp)), :seconds, :in_closure, 0, :weekday, 0, :observed, :assignments, :slots, 0)
            ON CONFLICT (population_id, wall_seconds, bucket_seconds, bucket_start)
            DO UPDATE SET in_closure = h.in_closure | EXCLUDED.in_closure,
                weekday_reference = h.weekday_reference | EXCLUDED.weekday_reference,
                {$metric}_observed_area = EXCLUDED.{$metric}_observed_area,
                {$metric}_reference_assignment_count = EXCLUDED.{$metric}_reference_assignment_count,
                {$metric}_reference_slot_count = EXCLUDED.{$metric}_reference_slot_count,
                {$metric}_blocked_slot_count = 0
            SQL, [
            'population' => $populationId,
            'start' => $row['bucket_start'],
            'end' => $row['bucket_end'],
            'seconds' => $seconds,
            'in_closure' => $row['in_closure'] ? $bit : 0,
            'weekday' => null === $row['expected_area'] ? 0 : $bit,
            'observed' => $row['observed_area'],
            'assignments' => (int) $assignments,
            'slots' => null === $row['expected_area'] ? 0 : self::SLOTS,
        ]);
    }
}
