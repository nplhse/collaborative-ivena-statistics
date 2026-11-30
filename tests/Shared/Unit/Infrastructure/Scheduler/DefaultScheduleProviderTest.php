<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Scheduler;

use App\Analytics\Application\Message\AggregateDailyAnalyticsMessage;
use App\Analytics\Infrastructure\Scheduler\AnalyticsScheduleContribution;
use App\Engagement\Application\Message\SendMonthlySubmissionRemindersMessage;
use App\Engagement\Infrastructure\Scheduler\ReminderScheduleContribution;
use App\Kpi\Application\Message\GenerateDailyKpisMessage;
use App\Kpi\Infrastructure\Scheduler\KpiScheduleContribution;
use App\Shared\Infrastructure\Scheduler\DefaultScheduleProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;
use Symfony\Component\Scheduler\Trigger\StaticMessageProvider;
use Symfony\Contracts\Cache\CacheInterface;

final class DefaultScheduleProviderTest extends TestCase
{
    public function testScheduleIncludesKpiReminderAndAnalyticsJobs(): void
    {
        $cache = $this->createStub(CacheInterface::class);
        $provider = new DefaultScheduleProvider($cache, [
            new KpiScheduleContribution(),
            new ReminderScheduleContribution(),
            new AnalyticsScheduleContribution(),
        ]);

        $recurringMessages = $provider->getSchedule()->getRecurringMessages();

        self::assertSame([
            ['0 */6 * * *', CronExpressionTrigger::class, StaticMessageProvider::class, [GenerateDailyKpisMessage::class]],
            ['0 8 * * *', CronExpressionTrigger::class, StaticMessageProvider::class, [SendMonthlySubmissionRemindersMessage::class]],
            ['15 2 * * *', CronExpressionTrigger::class, StaticMessageProvider::class, [AggregateDailyAnalyticsMessage::class]],
        ], array_values(array_map($this->describe(...), $recurringMessages)));
    }

    /**
     * @return array{string, class-string, class-string, list<class-string>}
     */
    private function describe(RecurringMessage $recurringMessage): array
    {
        $trigger = $recurringMessage->getTrigger();
        $messageProvider = $recurringMessage->getProvider();
        $messages = $messageProvider->getMessages(new MessageContext(
            name: 'default',
            id: 'test-'.(string) $trigger,
            trigger: $trigger,
            triggeredAt: new \DateTimeImmutable('2026-11-27 10:00:00'),
        ));

        return [
            (string) $trigger,
            $trigger::class,
            $messageProvider::class,
            array_values(array_map(static fn (object $message): string => $message::class, iterator_to_array($messages, false))),
        ];
    }
}
