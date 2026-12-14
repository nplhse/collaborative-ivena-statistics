<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Application\Inbox;

use App\Tests\Support\Notification\InboxEntries;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InboxEntryTest extends TestCase
{
    #[DataProvider('readStates')]
    public function testIsReadOnceItHasAReadTime(?\DateTimeImmutable $readAt, bool $expected): void
    {
        $entry = InboxEntries::entry(1, readAt: $readAt);

        self::assertSame($expected, $entry->isRead());
    }

    /**
     * @return iterable<string, array{?\DateTimeImmutable, bool}>
     */
    public static function readStates(): iterable
    {
        yield 'unread' => [null, false];
        yield 'read' => [new \DateTimeImmutable('2026-10-22 13:00:00'), true];
    }
}
