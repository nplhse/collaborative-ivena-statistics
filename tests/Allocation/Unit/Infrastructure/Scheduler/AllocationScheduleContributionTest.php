<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Infrastructure\Scheduler;

use App\Allocation\Application\Message\DeleteUnusedReferringTermsMessage;
use App\Allocation\Infrastructure\Scheduler\AllocationScheduleContribution;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;

final class AllocationScheduleContributionTest extends TestCase
{
    public function testDeletesUnusedReferringTermsDailyAndRecordsTheRun(): void
    {
        $contribution = new AllocationScheduleContribution();
        $message = $contribution->recurringMessages()[0];
        $context = new MessageContext('default', $message->getId(), $message->getTrigger(), new \DateTimeImmutable('2026-11-21 12:00'));

        self::assertSame(
            '2026-11-22 05:50 +01:00',
            $message->getTrigger()->getNextRunDate(new \DateTimeImmutable('2026-11-21 12:00', new \DateTimeZone('Europe/Berlin')))?->format('Y-m-d H:i P'),
        );
        self::assertEquals([new DeleteUnusedReferringTermsMessage()], [...$message->getMessages($context)]);
        self::assertSame([DeleteUnusedReferringTermsMessage::class => 'referring_term_cleanup'], $contribution->recordedJobs());
    }
}
