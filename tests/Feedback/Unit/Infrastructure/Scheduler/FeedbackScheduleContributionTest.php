<?php

declare(strict_types=1);

namespace App\Tests\Feedback\Unit\Infrastructure\Scheduler;

use App\Feedback\Application\Message\PurgeQuarantinedFeedbackMessage;
use App\Feedback\Application\Message\SendFeedbackQuarantineSummaryMessage;
use App\Feedback\Infrastructure\Scheduler\FeedbackScheduleContribution;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;

/**
 * The next runs after Saturday, 2026-11-21 12:00 in Berlin.
 */
#[CoversClass(FeedbackScheduleContribution::class)]
final class FeedbackScheduleContributionTest extends TestCase
{
    /** @return iterable<string, array{int, string, class-string}> */
    public static function jobs(): iterable
    {
        yield 'summary on Monday at 08:00' => [0, '2026-11-23 08:00 +01:00', SendFeedbackQuarantineSummaryMessage::class];
        yield 'purge daily at 04:10' => [1, '2026-11-22 04:10 +01:00', PurgeQuarantinedFeedbackMessage::class];
    }

    /** @param class-string $messageClass */
    #[DataProvider('jobs')]
    public function testSchedulesTheJobInBerlinTime(int $index, string $nextRun, string $messageClass): void
    {
        $message = new FeedbackScheduleContribution()->recurringMessages()[$index];

        self::assertSame([$nextRun, $messageClass], [$this->nextRun($message), $this->scheduledClass($message)]);
    }

    public function testRecordsTheJobsUnderTheirJobRunNames(): void
    {
        $recorded = new FeedbackScheduleContribution()->recordedJobs();

        self::assertSame([
            SendFeedbackQuarantineSummaryMessage::class => 'feedback_quarantine_summary',
            PurgeQuarantinedFeedbackMessage::class => 'feedback_quarantine_purge',
        ], $recorded);
    }

    private function nextRun(RecurringMessage $message): ?string
    {
        return $message->getTrigger()
            ->getNextRunDate(new \DateTimeImmutable('2026-11-21 12:00', new \DateTimeZone('Europe/Berlin')))
            ?->format('Y-m-d H:i P');
    }

    private function scheduledClass(RecurringMessage $message): string
    {
        $context = new MessageContext('default', $message->getId(), $message->getTrigger(), new \DateTimeImmutable('2026-11-21 12:00'));
        $scheduled = [...$message->getMessages($context)];

        return implode(', ', array_map(static fn (object $item): string => $item::class, $scheduled));
    }
}
