<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Infrastructure\Scheduler;

use App\Notification\Application\Message\CleanUpNotificationsMessage;
use App\Notification\Application\Message\ReconcileNotificationsMessage;
use App\Notification\Infrastructure\Scheduler\NotificationScheduleContribution;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;

final class NotificationScheduleContributionTest extends TestCase
{
    public function testContributesTwoRecurringMessages(): void
    {
        $messages = new NotificationScheduleContribution()->recurringMessages();

        self::assertCount(2, $messages);
    }

    /**
     * @param class-string $messageClass
     */
    #[DataProvider('schedules')]
    public function testSchedulesTheMessage(int $index, string $messageClass, string $cron): void
    {
        $recurring = new NotificationScheduleContribution()->recurringMessages()[$index];

        self::assertSame([$messageClass], $this->messageClasses($recurring));
        self::assertStringContainsString($cron, (string) $recurring->getTrigger());
    }

    /**
     * @return iterable<string, array{int, class-string, string}>
     */
    public static function schedules(): iterable
    {
        yield 'daily cleanup' => [0, CleanUpNotificationsMessage::class, '45 2 * * *'];
        yield 'hourly reconciliation' => [1, ReconcileNotificationsMessage::class, '17 * * * *'];
    }

    /**
     * @return list<class-string>
     */
    private function messageClasses(RecurringMessage $recurring): array
    {
        $context = new MessageContext('default', $recurring->getId(), $recurring->getTrigger(), new \DateTimeImmutable('2026-10-22 12:00:00'));

        return array_values(array_map(static fn (object $message): string => $message::class, [...$recurring->getMessages($context)]));
    }
}
