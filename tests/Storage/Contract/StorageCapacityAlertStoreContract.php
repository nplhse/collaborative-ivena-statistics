<?php

declare(strict_types=1);

namespace App\Tests\Storage\Contract;

use App\Storage\Application\Contract\StorageCapacityAlertStoreInterface;
use App\Storage\Domain\Enum\CapacityLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Expectations every StorageCapacityAlertStoreInterface meets (ADR 017, "Notifications").
 */
abstract class StorageCapacityAlertStoreContract extends KernelTestCase
{
    public function testTheLastNotifiedLevelIsNormalBeforeAnyRecording(): void
    {
        $level = $this->store()->lastNotifiedLevel();

        self::assertSame(CapacityLevel::Normal, $level);
    }

    public function testRemembersTheRecordedLevel(): void
    {
        $this->store()->recordNotified(CapacityLevel::Warning, new \DateTimeImmutable('2026-10-24'), new \DateTimeImmutable('2026-10-24 03:31'));

        $this->forgetLoaded();
        self::assertSame(CapacityLevel::Warning, $this->store()->lastNotifiedLevel());
    }

    public function testALaterRecordingReplacesTheLevel(): void
    {
        $this->store()->recordNotified(CapacityLevel::Warning, new \DateTimeImmutable('2026-10-24'), new \DateTimeImmutable('2026-10-24 03:31'));
        $this->forgetLoaded();

        $this->store()->recordNotified(CapacityLevel::Notice, new \DateTimeImmutable('2026-10-25'), new \DateTimeImmutable('2026-10-25 03:31'));

        $this->forgetLoaded();
        self::assertSame(CapacityLevel::Notice, $this->store()->lastNotifiedLevel());
    }

    public function testNeverRecordsAnUnknownLevel(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->store()->recordNotified(CapacityLevel::Unknown, new \DateTimeImmutable('2026-10-25'), new \DateTimeImmutable('2026-10-25 03:31'));
    }

    abstract protected function store(): StorageCapacityAlertStoreInterface;

    /** Drops loaded objects, so the next read comes from the storage behind the store. */
    abstract protected function forgetLoaded(): void;
}
