<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Domain\Enum;

use App\Research\Domain\Enum\TimelineEventType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every timeline event has a translation key and an icon that exists in assets/icons/tabler (ADR 045).
 */
final class TimelineEventTypeTest extends TestCase
{
    /**
     * @return iterable<string, array{TimelineEventType}>
     */
    public static function types(): iterable
    {
        foreach (TimelineEventType::cases() as $type) {
            yield $type->value => [$type];
        }
    }

    #[DataProvider('types')]
    public function testEveryEventHasALabelKeyNamedAfterIt(TimelineEventType $type): void
    {
        $labelKey = $type->labelKey();

        self::assertSame('data_request.timeline.event.'.$type->value, $labelKey);
    }

    #[DataProvider('types')]
    public function testEveryEventHasATablerIconThatExists(TimelineEventType $type): void
    {
        $icon = $type->icon();

        self::assertStringStartsWith('tabler:', $icon);
        self::assertFileExists(\dirname(__DIR__, 5).'/assets/icons/tabler/'.substr($icon, 7).'.svg');
    }
}
