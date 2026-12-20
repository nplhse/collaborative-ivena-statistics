<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use App\User\Domain\Factory\UserFactory;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * Small cells of lists that hold exactly as many values as their limit (#1858, #2518). Three foreign hospitals A, B,
 * C in March 2026, 101 cases:
 *   indications LimitInd1–LimitInd8: 11 cases each (A 5, B 3, C 3)
 *   indication  LimitInd9:           10 cases      (A 4, B 3, C 3), the smallest shown one
 *   indication  LimitIndSmall:        3 cases      (A 1, B 1, C 1) → "< 10"
 * These are 10 indications, the limit of the top list (limit 10) and of the overview sidebar. The departments are
 * LimitDep1 (LimitInd1, 11 cases), LimitDep2 (LimitInd2–3, 22), LimitDep3 (LimitInd4–5, 22), LimitDep4 (LimitInd6–9,
 * 43) and LimitDepSmall (LimitIndSmall, 3): 5 departments, the limit of the overview cards and of the monthly
 * report's top tables.
 *
 * Every list shows every value, so its rows add up to the total: next to the small cell, the smallest shown one is
 * hidden as well. The cases are created once for the class (#2817).
 */
#[Group('materialized-view')]
#[ShareSetUpBeforeClassChanges]
final class CellSuppressionAtTheLimitControllerTest extends DashboardControllerTestCase
{
    use ClockSensitiveTrait;
    use CreatesDataForTheClass;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        self::createDataForTheClass(static function (): void {
            self::seed();
        });
    }

    public function testTopListWithExactlyTheLimitHidesTheSmallestShownCellToo(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/top-lists/top_diagnoses?scope=public&period=all&limit=10');

        $this->assertResponseIsSuccessful();
        $rows = $crawler->filter('[data-testid="stats-top-lists-widget"] table.table-striped tbody tr');
        self::assertCount(10, $rows);
        self::assertSame(
            [['LimitInd9', 'hidden'], ['LimitIndSmall', '< 10']],
            $this->hiddenRows($rows),
        );
    }

    public function testOverviewSidebarWithExactlyTheLimitHidesTheSmallestShownCellToo(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        $rows = $crawler->filter('[data-testid="stats-executive-indications"] tbody tr');
        self::assertCount(10, $rows);
        self::assertSame(
            [['LimitInd9', 'hidden'], ['LimitIndSmall', '< 10']],
            $this->hiddenRows($rows),
        );
    }

    public function testOverviewTopCardWithExactlyTheLimitHidesTheSmallestShownCellToo(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/overview/top-reports?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        $rows = $crawler->filter('[data-testid="stats-overview-top-departments"] tbody tr');
        self::assertCount(5, $rows);
        self::assertSame(
            [['LimitDep1', 'hidden'], ['LimitDepSmall', '< 10']],
            $this->hiddenRows($rows),
        );
    }

    public function testMonthlyReportTopDepartmentsWithExactlyTheLimitHideTheSmallestShownCellToo(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/reports/monthly?scope=public&year=2026&month=3');

        $this->assertResponseIsSuccessful();
        // The third table of the monthly tops lists the departments; its limit is 5.
        $rows = $crawler->filter('[data-testid="stats-monthly-report-tops"] > div')->eq(2)->filter('tbody tr');
        self::assertCount(5, $rows);
        self::assertSame(
            [['LimitDep1', 'hidden'], ['LimitDepSmall', '< 10']],
            $this->hiddenRows($rows),
        );
    }

    /**
     * @return list<array{string, string}> label and count text of the rows that do not show a number
     */
    private function hiddenRows(Crawler $rows): array
    {
        $cells = $rows->each(static fn (Crawler $row): array => [
            trim($row->filter('td')->eq(1)->text()),
            trim($row->filter('td')->eq(2)->text()),
        ]);

        return array_values(array_filter($cells, static fn (array $cell): bool => !is_numeric($cell[1])));
    }

    private static function seed(): void
    {
        $user = UserFactory::createOne(['username' => 'cell-limit-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'CellLimitState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'CellLimitDispatch', 'state' => $state]);
        SpecialityFactory::createOne(['name' => 'CellLimitSpec']);
        AssignmentFactory::createOne(['name' => 'CellLimitAssign']);
        IndicationRawFactory::createOne(['name' => 'CellLimitRaw']);

        $departments = [];
        foreach (['LimitDep1', 'LimitDep2', 'LimitDep3', 'LimitDep4', 'LimitDepSmall'] as $name) {
            $departments[$name] = DepartmentFactory::createOne(['name' => $name]);
        }

        // [indication, department, cases of A, B, C]
        $cells = [
            ['LimitInd1', 'LimitDep1', 5, 3, 3],
            ['LimitInd2', 'LimitDep2', 5, 3, 3],
            ['LimitInd3', 'LimitDep2', 5, 3, 3],
            ['LimitInd4', 'LimitDep3', 5, 3, 3],
            ['LimitInd5', 'LimitDep3', 5, 3, 3],
            ['LimitInd6', 'LimitDep4', 5, 3, 3],
            ['LimitInd7', 'LimitDep4', 5, 3, 3],
            ['LimitInd8', 'LimitDep4', 5, 3, 3],
            ['LimitInd9', 'LimitDep4', 4, 3, 3],
            ['LimitIndSmall', 'LimitDepSmall', 1, 1, 1],
        ];

        $hospitals = [];
        $importIds = [];
        foreach (['A', 'B', 'C'] as $name) {
            $hospital = HospitalFactory::createOne([
                'name' => 'CellLimitHospital'.$name,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'tier' => HospitalTier::FULL,
                'location' => HospitalLocation::URBAN,
                // Not the signed-in viewer's hospitals.
                'owner' => $user,
                'createdBy' => $user,
            ]);
            $import = ImportFactory::createOne(['name' => 'CellLimitImport'.$name, 'hospital' => $hospital, 'createdBy' => $user]);
            $hospitals[] = [$hospital, $import];
            $importIds[] = (int) $import->getId();
        }

        flush_after(static function () use ($cells, $hospitals, $state, $dispatchArea, $departments): void {
            $hour = 0;
            foreach ($cells as [$indicationName, $departmentName, $casesA, $casesB, $casesC]) {
                $indication = IndicationNormalizedFactory::createOne(['name' => $indicationName]);
                foreach ([$casesA, $casesB, $casesC] as $index => $count) {
                    [$hospital, $import] = $hospitals[$index];
                    for ($i = 0; $i < $count; ++$i, ++$hour) {
                        $createdAt = new \DateTimeImmutable('2026-03-01 00:00:00')->modify(\sprintf('+%d hours', $hour));
                        AllocationFactory::createOne([
                            'import' => $import,
                            'hospital' => $hospital,
                            'state' => $state,
                            'dispatchArea' => $dispatchArea,
                            'department' => $departments[$departmentName],
                            'indicationNormalized' => $indication,
                            'createdAt' => $createdAt,
                            'arrivalAt' => $createdAt->modify('+20 minutes'),
                        ]);
                    }
                }
            }
        });

        self::rebuildProjectionForImports($importIds);
        self::refreshOverviewMaterializedViews();
    }
}
