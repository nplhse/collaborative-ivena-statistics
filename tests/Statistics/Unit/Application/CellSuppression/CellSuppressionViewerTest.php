<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\CellSuppression;

use App\Statistics\Application\CellSuppression\CellSuppressionViewer;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;

final class CellSuppressionViewerTest extends TestCase
{
    public function testAdministratorsAreExemptOthersAreRestrictedWithTheirOwnHospitals(): void
    {
        $admin = new User();
        $participant = new User();
        $access = $this->createStub(HospitalAccessInterface::class);
        $access->method('isAdminHospitalScopeUser')->willReturnCallback(static fn (User $user): bool => $user === $admin);
        $access->method('accessibleHospitalIds')->willReturn([4, 7]);
        $viewer = new CellSuppressionViewer($access);

        self::assertSame(
            [null, [4, 7], []],
            [$viewer->ownHospitalIds($admin), $viewer->ownHospitalIds($participant), $viewer->ownHospitalIds(null)],
        );
    }
}
