<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Generator\Application;

use App\DataFixtures\Generator\Application\UploadTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class UploadTimeTest extends TestCase
{
    #[DataProvider('seeds')]
    public function testAnImportIsUploadedOneToThreeDaysAfterItsDataDuringOfficeHours(int $seed): void
    {
        $uploadedAt = UploadTime::after('2026-08-31', new \DateTimeImmutable('2026-12-31 23:59:59'), new Randomizer(new Mt19937($seed)));

        self::assertGreaterThanOrEqual('2026-09-01', $uploadedAt->format('Y-m-d'));
        self::assertLessThanOrEqual('2026-09-03', $uploadedAt->format('Y-m-d'));
        self::assertGreaterThanOrEqual(7, (int) $uploadedAt->format('G'));
        self::assertLessThanOrEqual(17, (int) $uploadedAt->format('G'));
    }

    #[DataProvider('seeds')]
    public function testTheRunningMonthIsUploadedOnItsLastDay(int $seed): void
    {
        self::assertSame('2026-09-30', UploadTime::after('2026-09-30', new \DateTimeImmutable('2026-09-30 23:59:59'), new Randomizer(new Mt19937($seed)))->format('Y-m-d'));
    }

    #[DataProvider('seeds')]
    public function testTheUploadIsNeverAfterTheLastDayOfThePeriod(int $seed): void
    {
        self::assertLessThanOrEqual('2026-09-30', UploadTime::after('2026-09-29', new \DateTimeImmutable('2026-09-30 23:59:59'), new Randomizer(new Mt19937($seed)))->format('Y-m-d'));
    }

    public function testTheSameStreamGivesTheSameTime(): void
    {
        $lastDay = new \DateTimeImmutable('2026-12-31 23:59:59');

        self::assertEquals(
            UploadTime::after('2026-08-31', $lastDay, new Randomizer(new Mt19937(740))),
            UploadTime::after('2026-08-31', $lastDay, new Randomizer(new Mt19937(740))),
        );
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function seeds(): iterable
    {
        foreach (range(0, 49) as $seed) {
            yield 'seed '.$seed => [$seed];
        }
    }
}
