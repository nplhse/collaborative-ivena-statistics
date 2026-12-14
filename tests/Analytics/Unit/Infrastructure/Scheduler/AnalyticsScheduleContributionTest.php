<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Unit\Infrastructure\Scheduler;

use App\Analytics\Application\Message\AggregateDailyAnalyticsMessage;
use App\Analytics\Infrastructure\Scheduler\AnalyticsScheduleContribution;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;

final class AnalyticsScheduleContributionTest extends TestCase
{
    public function testAggregatesDailyAtQuarterPastTwoInBerlin(): void
    {
        $trigger = new AnalyticsScheduleContribution()->recurringMessages()[0]->getTrigger();

        $next = $trigger->getNextRunDate(new \DateTimeImmutable('2026-10-25 12:00', new \DateTimeZone('Europe/Berlin')));

        self::assertSame('2026-10-26 02:15 +01:00', $next?->format('Y-m-d H:i P'));
    }

    public function testSchedulesTheDailyAggregation(): void
    {
        $messages = new AnalyticsScheduleContribution()->recurringMessages();
        $context = new MessageContext('default', $messages[0]->getId(), $messages[0]->getTrigger(), new \DateTimeImmutable('2026-10-26 02:15', new \DateTimeZone('Europe/Berlin')));

        $scheduled = iterator_to_array($messages[0]->getMessages($context), false);

        self::assertCount(1, $messages);
        self::assertEquals([new AggregateDailyAnalyticsMessage()], $scheduled);
    }

    public function testRecordsTheAggregationAsAnalyticsJob(): void
    {
        $jobs = new AnalyticsScheduleContribution()->recordedJobs();

        self::assertSame([AggregateDailyAnalyticsMessage::class => 'analytics_aggregation'], $jobs);
    }
}
