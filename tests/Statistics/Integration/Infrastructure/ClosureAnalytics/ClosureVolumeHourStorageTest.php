<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Infrastructure\ClosureAnalytics;

use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeRate;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeReferenceMode;
use App\Statistics\ClosureAnalytics\Infrastructure\Projection\ClosureVolumeHourStorage;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The storage keeps counters only; the view calculates the other values. The rows are written like a rebuild
 * publishes them and read back through the view (#3507).
 */
#[CoversClass(ClosureVolumeHourStorage::class)]
final class ClosureVolumeHourStorageTest extends DatabaseKernelTestCase
{
    private const array ROW = [
        'event_id' => 1,
        'scope' => 'department',
        'hospital_id' => 7,
        'speciality_id' => 2,
        'department_id' => 3,
        'metric_kind' => 'emergency',
        'bucket_start' => '2026-06-02 10:00:00',
        'bucket_end' => '2026-06-02 11:00:00',
        'in_closure' => 'true',
        'observed_area' => '2.0000',
        'expected_area' => '1.5000',
        'observed_hospital' => '9.0000',
        'expected_hospital' => '7.1234',
        'evaluable_seconds' => 3600,
        'bucket_seconds' => 3600,
        'reference_slot_count' => 8,
        'blocked_slot_count' => 1,
        'reference_assignment_count' => 12,
        'reference_mode' => 'weekday_hour',
        'influenced' => 'false',
        'quality' => 'reliable',
        'closure_relevance' => 'closed',
        'closed_department_count' => 1,
        'provisional' => 'true',
        'provisional_reason' => 'awaiting_closures',
        'reference_cutoff' => '2026-06-02 10:00:00',
    ];

    public function testTheViewReturnsTheRowsOfTheRebuild(): void
    {
        $rows = [
            // 12 assignments on 8 slots: 1.5 per hour.
            self::ROW,
            // The other metric cuts the same hour at 10:15: 1 on 8 slots, a quarter of an hour, is 0.03125. The rebuild
            // rounds this floating-point value to 0.0312, exact decimals would give 0.0313.
            [
                'metric_kind' => 'inpatient',
                'bucket_end' => '2026-06-02 10:15:00',
                'in_closure' => 'false',
                'observed_area' => '0.0000',
                'expected_area' => '0.0312',
                'evaluable_seconds' => 900,
                'bucket_seconds' => 900,
                'reference_assignment_count' => 1,
                'reference_mode' => 'day_time_bucket',
                'influenced' => 'true',
                'quality' => 'limited',
                'closure_relevance' => 'partial',
                'closed_department_count' => 2,
                'reference_cutoff' => '2026-06-02 09:00:00',
            ] + self::ROW,
            // Three free slots are too few for a reference: no expected volume, although assignments were counted.
            [
                'metric_kind' => 'outpatient',
                'expected_area' => null,
                'expected_hospital' => null,
                'reference_slot_count' => 3,
                'reference_assignment_count' => 4,
                'reference_mode' => 'insufficient',
                'quality' => 'insufficient',
            ] + self::ROW,
            // No import covers the hour: nothing observed, the reference stays.
            [
                'metric_kind' => 'resus',
                'observed_area' => null,
                'observed_hospital' => null,
                'evaluable_seconds' => 0,
                'quality' => 'incomplete',
            ] + self::ROW,
        ];

        self::assertEquals($rows, $this->publishAndRead($rows));
    }

    public function testTheRepeatedHourOfTheFallBackNightKeepsBothPasses(): void
    {
        // One hour on the wall clock with 7200 seconds: 12 on 8 slots per hour give 3 in both passes together.
        $row = [
            'bucket_start' => '2026-10-25 02:00:00',
            'bucket_end' => '2026-10-25 03:00:00',
            'expected_area' => '3.0000',
            'evaluable_seconds' => 7200,
            'bucket_seconds' => 7200,
        ] + self::ROW;

        self::assertEquals([$row], $this->publishAndRead([$row]));
    }

    /**
     * The view repeats the formula of ClosureVolumeRate, because the expected volume is not stored. This test fails when
     * only one of both changes: the pages would then keep showing the old expected volume.
     */
    public function testTheViewCalculatesTheExpectedVolumeLikeTheRebuild(): void
    {
        $rows = [];
        $hour = new \DateTimeImmutable('2026-06-02 00:00:00');
        foreach ([[1, 8, 900], [2, 7, 1200], [5, 24, 2700], [13, 42, 3600], [75, 28, 60], [3, 4, 7200]] as $i => [$assignments, $slots, $seconds]) {
            $start = $hour->modify('+'.($i * 3).' hours');
            $rate = new ClosureVolumeRate($assignments / $slots, ClosureVolumeReferenceMode::WeekdayHour, $slots, $assignments);
            $rows[] = [
                'bucket_start' => $start->format('Y-m-d H:i:s'),
                'bucket_end' => $start->modify("+{$seconds} seconds")->format('Y-m-d H:i:s'),
                'expected_area' => \sprintf('%.4F', $rate->expectedForSeconds($seconds)),
                'evaluable_seconds' => $seconds,
                'bucket_seconds' => $seconds,
                'reference_slot_count' => $slots,
                'reference_assignment_count' => $assignments,
            ] + self::ROW;
        }

        self::assertEquals($rows, $this->publishAndRead($rows));
    }

    /**
     * @param list<array<string, int|string|null>> $rows
     *
     * @return list<array<string, int|string|null>>
     */
    private function publishAndRead(array $rows): array
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('CREATE TEMPORARY TABLE storage_rows AS SELECT * FROM closure_volume_hour');
        foreach ($rows as $row) {
            $connection->insert('storage_rows', $row);
        }
        foreach (ClosureVolumeHourStorage::insertFromRowsSql('storage_rows') as $statement) {
            $connection->executeStatement($statement);
        }
        $connection->executeStatement('DROP TABLE storage_rows');

        $columns = implode(', ', array_keys(self::ROW));
        /** @var list<array<string, int|string|null>> $read */
        $read = $connection->fetchAllAssociative("SELECT {$columns} FROM closure_volume_hour ORDER BY array_position(ARRAY['emergency', 'inpatient', 'outpatient', 'resus', 'cathlab'], metric_kind::text), bucket_start");

        return array_map(static fn (array $row): array => array_map(
            static fn (mixed $value): mixed => \is_bool($value) ? ($value ? 'true' : 'false') : $value,
            $row,
        ), $read);
    }
}
