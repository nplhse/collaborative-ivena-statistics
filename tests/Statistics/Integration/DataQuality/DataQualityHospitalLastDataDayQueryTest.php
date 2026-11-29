<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\DataQuality;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Statistics\DataQuality\Infrastructure\Query\DataQualityHospitalLastDataDayQuery;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;

/**
 * #578: the last day with data is the later of the covered export period and the last allocation.
 */
final class DataQualityHospitalLastDataDayQueryTest extends DatabaseKernelTestCase
{
    private int $nextProjectionId = 1;

    public function testTheLastDayComesFromExportPeriodsAndAllocations(): void
    {
        self::bootKernel();

        // Export ends on 1 July at midnight, so it covers up to 30 June; the last case is on 28 June.
        $exported = $this->hospital();
        $this->cases($exported, ['2026-06-05', '2026-06-28']);
        $this->import($exported, '2026-07-01 00:00:00', ImportStatus::COMPLETED);
        // A failed import with a later export end does not count.
        $this->import($exported, '2026-08-01 00:00:00', ImportStatus::FAILED);
        // No export period stored: the last case decides.
        $casesOnly = $this->hospital();
        $this->cases($casesOnly, ['2026-06-03', '2026-06-15']);
        // Data after the period count as well.
        $later = $this->hospital();
        $this->cases($later, ['2026-06-10', '2026-07-10']);
        // Data before the period only: not part of the result.
        $before = $this->hospital();
        $this->cases($before, ['2026-05-20']);
        // Outside the hospital scope.
        $outside = $this->hospital();
        $this->cases($outside, ['2026-06-10']);

        $query = self::getContainer()->get(DataQualityHospitalLastDataDayQuery::class);
        $june = new StatisticsPeriodBounds(new \DateTimeImmutable('2026-06-01'), new \DateTimeImmutable('2026-07-01'));
        $lastDays = $query->fetch($june, new StatisticsScopeCriteria([$this->id($exported), $this->id($casesOnly), $this->id($later), $this->id($before)]));

        self::assertSame([
            $this->id($exported) => '2026-06-30',
            $this->id($casesOnly) => '2026-06-15',
            $this->id($later) => '2026-07-10',
        ], array_map(static fn (\DateTimeImmutable $day): string => $day->format('Y-m-d'), $lastDays));
        self::assertSame([], $query->fetch($june, new StatisticsScopeCriteria([])));
    }

    private function hospital(): Hospital
    {
        return HospitalFactory::createOne(['isParticipating' => true]);
    }

    private function id(Hospital $hospital): int
    {
        return (int) $hospital->getId();
    }

    private function import(Hospital $hospital, string $exportEndsAt, ImportStatus $status): void
    {
        ImportFactory::createOne([
            'hospital' => $hospital,
            'type' => ImportType::ALLOCATION,
            'status' => $status,
            'exportStartsAt' => new \DateTimeImmutable('2026-06-01 00:00:00'),
            'exportEndsAt' => new \DateTimeImmutable($exportEndsAt),
        ]);
    }

    /**
     * @param list<string> $days
     */
    private function cases(Hospital $hospital, array $days): void
    {
        $connection = self::getContainer()->get(Connection::class);
        foreach ($days as $day) {
            $at = new \DateTimeImmutable($day.' 10:00:00');
            $connection->insert('allocation_stats_projection', [
                'id' => $this->nextProjectionId++,
                'import_id' => 1,
                'hospital_id' => $this->id($hospital),
                'state_id' => 1,
                'dispatch_area_id' => 1,
                'speciality_id' => 1,
                'department_id' => 1,
                'assignment_id' => 1,
                'created_at' => $at->format('Y-m-d H:i:s'),
                'arrival_at' => $at->format('Y-m-d H:i:s'),
                'created_year' => (int) $at->format('Y'),
                'created_quarter' => intdiv((int) $at->format('n') - 1, 3) + 1,
                'created_month' => (int) $at->format('n'),
                'created_week' => (int) $at->format('W'),
                'created_day' => (int) $at->format('j'),
                'created_weekday' => (int) $at->format('N'),
                'created_hour' => 10,
                'day_time_bucket_code' => 1,
                'shift_bucket_code' => 1,
                'transport_time_minutes' => 30,
                'urgency_code' => 1,
            ]);
        }
    }
}
