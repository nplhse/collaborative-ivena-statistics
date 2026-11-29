<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Infrastructure\Scheduler;

use App\Storage\Application\Message\MeasureStorageMessage;
use App\Storage\Infrastructure\Scheduler\StorageScheduleContribution;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;

final class StorageScheduleContributionTest extends TestCase
{
    public function testContributesOneRecurringMessage(): void
    {
        $contribution = new StorageScheduleContribution();

        $messages = $contribution->recurringMessages();

        self::assertCount(1, $messages);
    }

    public function testMeasuresDailyAtHalfPastThreeInBerlin(): void
    {
        $trigger = new StorageScheduleContribution()->recurringMessages()[0]->getTrigger();

        $next = $trigger->getNextRunDate(new \DateTimeImmutable('2026-10-25 12:00', new \DateTimeZone('Europe/Berlin')));

        self::assertStringContainsString('30 3 * * *', (string) $trigger);
        self::assertSame('2026-10-26 03:30 +01:00', $next?->format('Y-m-d H:i P'));
    }

    public function testSchedulesTheStorageMeasurement(): void
    {
        $message = new StorageScheduleContribution()->recurringMessages()[0];
        $context = new MessageContext('default', $message->getId(), $message->getTrigger(), new \DateTimeImmutable('2026-10-26 03:30', new \DateTimeZone('Europe/Berlin')));

        $scheduled = iterator_to_array($message->getMessages($context), false);

        self::assertCount(1, $scheduled);
        self::assertInstanceOf(MeasureStorageMessage::class, $scheduled[0]);
    }
}
