<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\ClosedDepartmentAssignments;

use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\ClosedDepartmentMetricsQuery;
use App\Statistics\ClosedDepartmentAssignments\Infrastructure\Query\ClosedDepartmentSliceQuery;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * #1041: the drawer narrows the closed assignments and all assignments alike.
 *
 * June 2025, one hospital, seven cases:
 * - department A (closed): urgency 1 twice, urgency 2 once
 * - department B (regular): urgency 1 once, urgency 2 three times
 *
 * Unfiltered: 3 of 7 closed. With urgency = 1: 2 of 3 closed.
 */
#[ResetDatabase]
final class ClosedDepartmentDrawerFilterQueryTest extends KernelTestCase
{
    use Factories;

    public function testTheDrawerNarrowsClosedAndAllAssignments(): void
    {
        self::bootKernel();
        $hospitalId = (int) HospitalFactory::createOne(['name' => 'Cda Drawer Hospital'])->getId();
        $departmentA = (int) DepartmentFactory::createOne(['name' => 'Cda Drawer A'])->getId();
        $departmentB = (int) DepartmentFactory::createOne(['name' => 'Cda Drawer B'])->getId();
        $this->case($hospitalId, $departmentA, true, 1, 2);
        $this->case($hospitalId, $departmentA, true, 1, 3);
        $this->case($hospitalId, $departmentA, true, 2, 4);
        $this->case($hospitalId, $departmentB, false, 1, 5);
        $this->case($hospitalId, $departmentB, false, 2, 6);
        $this->case($hospitalId, $departmentB, false, 2, 9);
        $this->case($hospitalId, $departmentB, false, 2, 10);

        $from = new \DateTimeImmutable('2025-06-01 00:00:00');
        $to = new \DateTimeImmutable('2025-07-01 00:00:00');
        $scope = new StatisticsScopeCriteria([$hospitalId]);
        $urgent = new StatisticsDrawerFilter(urgency: 1);
        $metrics = self::getContainer()->get(ClosedDepartmentMetricsQuery::class);
        $slice = self::getContainer()->get(ClosedDepartmentSliceQuery::class);

        $kpis = $metrics->fetchKpis($from, $to, $scope);
        self::assertSame([7, 3], [$kpis->totalCount, $kpis->closedCount]);
        $kpis = $metrics->fetchKpis($from, $to, $scope, $urgent);
        self::assertSame([3, 2], [$kpis->totalCount, $kpis->closedCount]);

        $details = $metrics->fetch($from, $to, $scope, $urgent);
        self::assertSame([2, 1], [$details->closedCount, $details->regularCount]);

        $summary = $slice->fetchSummary($from, $to, $scope, drawerFilter: $urgent);
        self::assertSame([['year' => 2025, 'month' => 6, 'closed' => 2, 'total' => 3]], $summary->timeSeriesRows);

        $rankings = $slice->fetchRankings($from, $to, $scope, drawerFilter: $urgent);
        self::assertSame('Cda Drawer A', $rankings->departments[0]['name']);
        self::assertSame([2, 2], [$rankings->departments[0]['closed'], $rankings->departments[0]['total']]);

        // A department filter keeps only department B: no closed assignment is left.
        $kpis = $metrics->fetchKpis($from, $to, $scope, new StatisticsDrawerFilter(department: $departmentB));
        self::assertSame([4, 0], [$kpis->totalCount, $kpis->closedCount]);
        self::assertSame([], $slice->fetchKinds($from, $to, $scope, ['department'], drawerFilter: new StatisticsDrawerFilter(department: $departmentB))->departments);
    }

    private function case(int $hospitalId, int $departmentId, bool $closed, int $urgency, int $day): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $at = new \DateTimeImmutable(\sprintf('2025-06-%02d 10:00:00', $day));
        $connection->insert('allocation_stats_projection', [
            'id' => (int) $connection->fetchOne('SELECT COALESCE(MAX(id), 0) + 1 FROM allocation_stats_projection'),
            'import_id' => 1,
            'hospital_id' => $hospitalId,
            'state_id' => 1,
            'dispatch_area_id' => 1,
            'speciality_id' => 1,
            'department_id' => $departmentId,
            'assignment_id' => 1,
            'department_was_closed' => $closed ? 'true' : 'false',
            'created_at' => $at->format('Y-m-d H:i:s'),
            'arrival_at' => $at->modify('+30 minutes')->format('Y-m-d H:i:s'),
            'created_year' => 2025,
            'created_quarter' => 2,
            'created_month' => 6,
            'created_week' => (int) $at->format('W'),
            'created_day' => $day,
            'created_weekday' => (int) $at->format('N'),
            'created_hour' => 10,
            'day_time_bucket_code' => 1,
            'shift_bucket_code' => 1,
            'transport_time_minutes' => 30,
            'urgency_code' => $urgency,
            'age' => 50,
        ]);
    }
}
