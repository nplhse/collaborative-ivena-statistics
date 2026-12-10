<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Scheduler;

use App\Shared\Application\Audit\Message\EraseExpiredAuditConnectionDataMessage;
use App\Shared\Infrastructure\Scheduler\AuditScheduleContribution;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;

/**
 * The audit retention job runs daily at 04:35 in Berlin (#1573); the next run after Saturday, 2026-11-21 12:00.
 */
final class AuditScheduleContributionTest extends TestCase
{
    public function testErasesConnectionDataDailyAndRecordsTheRun(): void
    {
        $contribution = new AuditScheduleContribution();
        $message = $contribution->recurringMessages()[0];
        $context = new MessageContext('default', $message->getId(), $message->getTrigger(), new \DateTimeImmutable('2026-11-21 12:00'));

        self::assertSame(
            '2026-11-22 04:35 +01:00',
            $message->getTrigger()->getNextRunDate(new \DateTimeImmutable('2026-11-21 12:00', new \DateTimeZone('Europe/Berlin')))?->format('Y-m-d H:i P'),
        );
        self::assertEquals([new EraseExpiredAuditConnectionDataMessage()], [...$message->getMessages($context)]);
        self::assertSame([EraseExpiredAuditConnectionDataMessage::class => 'audit_connection_data_retention'], $contribution->recordedJobs());
    }
}
