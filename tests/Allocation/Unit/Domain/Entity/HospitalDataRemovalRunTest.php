<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Entity;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalDataRemovalRun;
use App\Allocation\Domain\Enum\HospitalDataRemovalStatus;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * A new run of a hospital data removal (#1539) lists its steps in the given order, all pending.
 */
final class HospitalDataRemovalRunTest extends TestCase
{
    public function testANewRunHasEveryStepPendingInOrder(): void
    {
        $hospital = new Hospital();
        $user = new User();

        $run = new HospitalDataRemovalRun($hospital, $user, ['encounters', 'imports', 'kpi'], new \DateTimeImmutable('2026-12-10 12:00:00'));

        self::assertNull($run->getId());
        self::assertSame($hospital, $run->getHospital());
        self::assertSame($user, $run->getRequestedBy());
        self::assertSame(HospitalDataRemovalStatus::Pending, $run->getStatus());
        self::assertSame(['encounters' => ['status' => 'pending'], 'imports' => ['status' => 'pending'], 'kpi' => ['status' => 'pending']], $run->getSteps());
        self::assertEquals(new \DateTimeImmutable('2026-12-10 12:00:00'), $run->getRequestedAt());
        self::assertNull($run->getFinishedAt());
    }
}
