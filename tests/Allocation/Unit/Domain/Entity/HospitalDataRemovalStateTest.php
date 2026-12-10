<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Entity;

use App\Allocation\Domain\Entity\Hospital;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * The removal state of a hospital (#1539, ADR 052 section 9): requesting it ends participation and responsibility and
 * blocks uploads until it is complete; completing it keeps the time and lifts the block.
 */
final class HospitalDataRemovalStateTest extends TestCase
{
    public function testANewHospitalHasNoRemoval(): void
    {
        $hospital = new Hospital();

        self::assertFalse($hospital->isDataRemovalPending());
        self::assertNull($hospital->getDataRemovalRequestedAt());
        self::assertNull($hospital->getDataRemovedAt());
    }

    public function testARequestEndsParticipationAndResponsibility(): void
    {
        $hospital = new Hospital();
        $hospital->setOwner(new User());
        $hospital->setIsParticipating(true);

        $hospital->requestDataRemoval(new \DateTimeImmutable('2026-12-10 12:00:00'));

        self::assertTrue($hospital->isDataRemovalPending());
        self::assertEquals(new \DateTimeImmutable('2026-12-10 12:00:00'), $hospital->getDataRemovalRequestedAt());
        self::assertFalse($hospital->isParticipating());
        self::assertNull($hospital->getParticipatingSince());
        self::assertNull($hospital->getOwner());
    }

    public function testCompletingKeepsTheTimeAndLiftsTheBlock(): void
    {
        $hospital = new Hospital();
        $hospital->requestDataRemoval(new \DateTimeImmutable('2026-12-10 12:00:00'));

        $hospital->completeDataRemoval(new \DateTimeImmutable('2026-12-10 12:05:00'));

        self::assertFalse($hospital->isDataRemovalPending());
        self::assertNull($hospital->getDataRemovalRequestedAt());
        self::assertEquals(new \DateTimeImmutable('2026-12-10 12:05:00'), $hospital->getDataRemovedAt());
    }
}
