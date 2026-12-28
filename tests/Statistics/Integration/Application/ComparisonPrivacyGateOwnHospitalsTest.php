<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Application;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Statistics\Application\ComparisonPrivacyGate;
use App\Statistics\Application\DTO\StatisticsPeriodBounds;
use App\Statistics\Application\DTO\StatisticsScopeCriteria;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;

/**
 * ADR 058: the comparison rule and the remainder check use every own hospital of the viewer, not only one of them.
 *
 * Fixture (hospital: cases in dispatch area 1 / outside it): own O1 10/0, own O2 90/90, foreign F1 5/0, F2 5/0, F3 0/5,
 * F4 0/5. With O1 and O2 own, the foreign cases are F1/F2 in the scope and F3/F4 in the remainder, 50 % each: shown.
 * With only O1 own (O2 foreign), O2 holds 90 of 100 foreign cases in the scope and 90 of 100 in the remainder: withheld.
 */
final class ComparisonPrivacyGateOwnHospitalsTest extends DatabaseKernelTestCase
{
    public function testUsesEveryOwnHospitalOfTheViewer(): void
    {
        $viewer = $this->seed(viewerOwnsO2: true);

        self::assertFalse($this->gate()->isWithheld($viewer, new StatisticsScopeCriteria(null, dispatchAreaId: 1), $this->period()));
    }

    public function testWithOnlyOneOwnHospitalTheDominantHospitalIsForeign(): void
    {
        $viewer = $this->seed(viewerOwnsO2: false);

        self::assertTrue($this->gate()->isWithheld($viewer, new StatisticsScopeCriteria(null, dispatchAreaId: 1), $this->period()));
    }

    private function seed(bool $viewerOwnsO2): User
    {
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $viewer = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $foreignOwner = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $id = static fn (User $owner): int => (int) HospitalFactory::createOne(['owner' => $owner])->getId();
        $o1 = $id($viewer);
        $o2 = $id($viewerOwnsO2 ? $viewer : $foreignOwner);
        [$f1, $f2, $f3, $f4] = [$id($foreignOwner), $id($foreignOwner), $id($foreignOwner), $id($foreignOwner)];

        $this->insertCases([[$o1, 1, 10], [$o2, 1, 90], [$o2, 2, 90], [$f1, 1, 5], [$f2, 1, 5], [$f3, 2, 5], [$f4, 2, 5]]);

        return $viewer;
    }

    private function gate(): ComparisonPrivacyGate
    {
        $gate = self::getContainer()->get(ComparisonPrivacyGate::class);
        self::assertInstanceOf(ComparisonPrivacyGate::class, $gate);

        return $gate;
    }

    private function period(): StatisticsPeriodBounds
    {
        return new StatisticsPeriodBounds(new \DateTimeImmutable('2024-03-01'), new \DateTimeImmutable('2024-04-01'));
    }

    /**
     * @param list<array{int, int, int}> $cases hospital id, dispatch area id, number of cases
     */
    private function insertCases(array $cases): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $id = 0;
        foreach ($cases as [$hospitalId, $dispatchAreaId, $count]) {
            for ($i = 0; $i < $count; ++$i) {
                $connection->insert('allocation_stats_projection', [
                    'id' => ++$id, 'import_id' => 1, 'hospital_id' => $hospitalId, 'state_id' => 1, 'dispatch_area_id' => $dispatchAreaId,
                    'speciality_id' => 1, 'department_id' => 1, 'assignment_id' => 1,
                    'created_at' => '2024-03-10 08:00:00', 'arrival_at' => '2024-03-10 08:00:00',
                    'created_year' => 2024, 'created_quarter' => 1, 'created_month' => 3, 'created_week' => 10,
                    'created_day' => 10, 'created_weekday' => 7, 'created_hour' => 8,
                    'day_time_bucket_code' => 1, 'shift_bucket_code' => 1, 'transport_time_minutes' => 30, 'urgency_code' => 1,
                ]);
            }
        }
    }
}
