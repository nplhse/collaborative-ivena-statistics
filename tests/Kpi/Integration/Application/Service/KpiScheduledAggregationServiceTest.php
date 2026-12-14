<?php

declare(strict_types=1);

namespace App\Tests\Kpi\Integration\Application\Service;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Kpi\Application\DTO\KpiScheduledAggregationResult;
use App\Kpi\Application\Service\KpiScheduledAggregationService;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The scheduled run aggregates yesterday and today (Berlin). What a day's rows contain is tested in
 * KpiAggregationServiceTest. Now is 03.06.2026 00:30 in Berlin (02.06.2026 22:30 UTC), so the Berlin days are the
 * 2nd and the 3rd, not the UTC days.
 */
final class KpiScheduledAggregationServiceTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    public function testAggregatesYesterdayAndTodayInBerlin(): void
    {
        self::bootKernel();
        self::mockTime(new \DateTimeImmutable('2026-06-02 22:30:00', new \DateTimeZone('UTC')));
        $user = UserFactory::createOne(['username' => 'kpi-scheduled']);
        $hospital = HospitalFactory::createOne(['owner' => $user]);
        ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $user,
            'createdAt' => new \DateTimeImmutable('2026-06-02 10:00:00', new \DateTimeZone('Europe/Berlin')),
            'status' => ImportStatus::COMPLETED,
        ]);

        $result = self::getContainer()->get(KpiScheduledAggregationService::class)->run();

        self::assertEquals(new KpiScheduledAggregationResult(
            dates: ['2026-06-02', '2026-06-03'],
            daysProcessed: 2,
            totalRows: 2,
            daysWithData: 1,
        ), $result);
    }
}
