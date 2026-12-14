<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Scheduler;

use App\Import\Application\Message\CheckImportCyclesMessage;
use App\Import\Application\Message\DeleteExpiredImportRawDataMessage;
use App\Import\Application\Message\PurgePendingImportUploadsMessage;
use App\Import\Infrastructure\Scheduler\ImportScheduleContribution;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;

final class ImportScheduleContributionTest extends TestCase
{
    public function testContributesThreeRecurringMessages(): void
    {
        $contribution = new ImportScheduleContribution();

        $messages = $contribution->recurringMessages();

        self::assertCount(3, $messages);
    }

    #[DataProvider('triggerProvider')]
    public function testSchedulesTheJobInBerlinTime(int $index, string $cron, string $nextRun): void
    {
        $trigger = new ImportScheduleContribution()->recurringMessages()[$index]->getTrigger();

        $next = $trigger->getNextRunDate(new \DateTimeImmutable('2026-10-25 12:00', new \DateTimeZone('Europe/Berlin')));

        self::assertStringContainsString($cron, (string) $trigger);
        self::assertSame($nextRun, $next?->format('Y-m-d H:i P'));
    }

    /**
     * @param class-string $messageClass
     */
    #[DataProvider('messageProvider')]
    public function testDispatchesTheJobMessage(int $index, string $messageClass): void
    {
        $message = new ImportScheduleContribution()->recurringMessages()[$index];
        $context = new MessageContext('default', $message->getId(), $message->getTrigger(), new \DateTimeImmutable('2026-10-26 06:15', new \DateTimeZone('Europe/Berlin')));

        $scheduled = iterator_to_array($message->getMessages($context), false);

        self::assertCount(1, $scheduled);
        self::assertInstanceOf($messageClass, $scheduled[0]);
    }

    /**
     * 2026-10-25 is the day the clocks go back, so 12:00 that day is already +01:00.
     *
     * @return iterable<string, array{int, string, string}>
     */
    public static function triggerProvider(): iterable
    {
        yield 'pending upload purge hourly at :25' => [0, '25 * * * *', '2026-10-25 12:25 +01:00'];
        yield 'cycle check daily at 06:15' => [1, '15 6 * * *', '2026-10-26 06:15 +01:00'];
        yield 'raw data retention daily at 04:45' => [2, '45 4 * * *', '2026-10-26 04:45 +01:00'];
    }

    /**
     * @return iterable<string, array{int, class-string}>
     */
    public static function messageProvider(): iterable
    {
        yield 'pending upload purge' => [0, PurgePendingImportUploadsMessage::class];
        yield 'cycle check' => [1, CheckImportCyclesMessage::class];
        yield 'raw data retention' => [2, DeleteExpiredImportRawDataMessage::class];
    }

    public function testRecordsBothJobsUnderTheirJobRunNames(): void
    {
        $contribution = new ImportScheduleContribution();

        $jobs = $contribution->recordedJobs();

        self::assertSame([
            PurgePendingImportUploadsMessage::class => 'import_pending_upload_purge',
            CheckImportCyclesMessage::class => 'import_cycle_check',
            DeleteExpiredImportRawDataMessage::class => 'import_raw_data_retention',
        ], $jobs);
    }
}
