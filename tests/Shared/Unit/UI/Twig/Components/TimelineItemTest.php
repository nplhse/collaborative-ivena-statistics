<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Twig\Components;

use App\Shared\UI\Twig\Components\TimelineItem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TimelineItemTest extends TestCase
{
    #[DataProvider('toneProvider')]
    public function testToneClassAcceptsOnlyKnownTones(string $tone, string $expectedClass): void
    {
        $item = new TimelineItem();
        $item->tone = $tone;

        $class = $item->getToneClass();

        self::assertSame($expectedClass, $class);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function toneProvider(): iterable
    {
        yield 'default' => ['default', 'timeline-tone-default'];
        yield 'known tone' => ['success', 'timeline-tone-success'];
        yield 'upper case is lowered' => ['DANGER', 'timeline-tone-danger'];
        yield 'unknown tone falls back to default' => ['purple', 'timeline-tone-default'];
    }

    public function testWithoutTimeThereIsNoUtcTime(): void
    {
        $item = new TimelineItem();

        $utc = $item->getUtcTime();

        self::assertNull($utc);
    }

    public function testUtcTimeConvertsTheTimeToUtc(): void
    {
        $item = new TimelineItem();
        $item->time = new \DateTimeImmutable('2026-11-30 10:15:00', new \DateTimeZone('Europe/Berlin'));

        $utc = $item->getUtcTime();

        self::assertSame('2026-11-30T09:15:00+00:00', $utc, 'Berlin is UTC+1 in November.');
    }

    public function testWithoutTimeThereIsNoLocalTime(): void
    {
        $item = new TimelineItem();

        $local = $item->getLocalTime();

        self::assertNull($local);
    }

    /**
     * 08:00 UTC on 1 July is 10:00 in Berlin (UTC+2 in summer).
     */
    #[DataProvider('localTimeProvider')]
    public function testLocalTimeUsesTheDisplayZoneAndFormat(string $timezone, string $format, string $expected): void
    {
        $item = new TimelineItem();
        $item->time = new \DateTimeImmutable('2026-07-01 08:00:00', new \DateTimeZone('UTC'));
        $item->timezone = $timezone;
        $item->timeFormat = $format;

        $local = $item->getLocalTime();

        self::assertSame($expected, $local);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function localTimeProvider(): iterable
    {
        yield 'default zone and format' => ['Europe/Berlin', 'd.m.Y H:i:s', '01.07.2026 10:00:00'];
        yield 'another zone' => ['UTC', 'd.m.Y H:i:s', '01.07.2026 08:00:00'];
        yield 'empty zone falls back to Berlin' => ['', 'd.m.Y H:i:s', '01.07.2026 10:00:00'];
        yield 'unknown zone falls back to Berlin' => ['Mars/Olympus', 'd.m.Y H:i:s', '01.07.2026 10:00:00'];
        yield 'own format' => ['Europe/Berlin', 'H:i', '10:00'];
    }
}
