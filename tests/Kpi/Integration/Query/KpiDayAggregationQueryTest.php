<?php

declare(strict_types=1);

namespace App\Tests\Kpi\Integration\Query;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Kpi\Infrastructure\Query\KpiDayAggregationQuery;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;

/**
 * The Berlin day a passed moment belongs to (#1915). One completed import of 100 rows (5 rejected) was created on
 * 10.05.2026 00:00 Berlin, one of 30 rows (3 rejected) on 09.05.2026 23:59:59 Berlin.
 */
final class KpiDayAggregationQueryTest extends DatabaseKernelTestCase
{
    private KpiDayAggregationQuery $query;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->query = self::getContainer()->get(KpiDayAggregationQuery::class);

        $user = UserFactory::createOne(['username' => 'kpi-day-query']);
        $hospital = HospitalFactory::createOne(['name' => 'KPI Day Hospital', 'owner' => $user]);
        foreach ([['2026-05-10 00:00:00', 100, 5], ['2026-05-09 23:59:59', 30, 3]] as [$berlinTime, $rows, $rejected]) {
            ImportFactory::createOne([
                'hospital' => $hospital,
                'createdBy' => $user,
                'createdAt' => new \DateTimeImmutable($berlinTime, new \DateTimeZone('Europe/Berlin')),
                'status' => ImportStatus::COMPLETED,
                'rowCount' => $rows,
                'rowsPassed' => $rows - $rejected,
                'rowsRejected' => $rejected,
            ]);
        }
    }

    public function testAUtcTimeBeforeMidnightBelongsToTheNextBerlinDay(): void
    {
        // 22:30 UTC on 09.05.2026 is 00:30 on 10.05. in Berlin (CEST, UTC+2).
        $global = $this->query->fetchGlobal(new \DateTimeImmutable('2026-05-09 22:30:00', new \DateTimeZone('UTC')));

        self::assertNotNull($global);
        self::assertSame(1, $global['importsCount']);
        self::assertSame(100, $global['recordsTotal']);
        self::assertSame(5, $global['recordsRejected']);
    }

    public function testAUtcTimeOfTheSameBerlinDayKeepsItsDay(): void
    {
        // 21:59:59 UTC on 09.05.2026 is 23:59:59 on 09.05. in Berlin.
        $perHospital = $this->query->fetchPerHospital(new \DateTimeImmutable('2026-05-09 21:59:59', new \DateTimeZone('UTC')));

        self::assertCount(1, $perHospital);
        self::assertSame(30, $perHospital[0]['recordsTotal']);
        self::assertSame(3, $perHospital[0]['recordsRejected']);
    }
}
