<?php

declare(strict_types=1);

namespace App\Tests\Engagement\Unit\Domain\Entity;

use App\Allocation\Domain\Entity\Hospital;
use App\Engagement\Application\Dto\MonthlyReminderTrigger;
use App\Engagement\Domain\Entity\MonthlyReminderDispatch;
use App\Engagement\Domain\Enum\MonthlyReminderDispatchStatus;
use PHPUnit\Framework\TestCase;

final class MonthlyReminderDispatchTest extends TestCase
{
    public function testANewDispatchIsQueuedWithoutDeliveryOrFailure(): void
    {
        $hospital = new Hospital();
        $queuedAt = new \DateTimeImmutable('2026-07-01 08:00:00', new \DateTimeZone('Europe/Berlin'));

        $dispatch = new MonthlyReminderDispatch($hospital, '2026-06', MonthlyReminderTrigger::Admin->value, $queuedAt, MonthlyReminderDispatchStatus::Queued, 'owner@example.test');

        self::assertSame($hospital, $dispatch->getHospital());
        self::assertSame(['2026-06', 'admin', $queuedAt, MonthlyReminderDispatchStatus::Queued, 'owner@example.test'], [
            $dispatch->getReportingPeriod(),
            $dispatch->getTrigger(),
            $dispatch->getSentAt(),
            $dispatch->getStatus(),
            $dispatch->getRecipientEmail(),
        ]);
        self::assertSame([null, null, null], [$dispatch->getFailureReason(), $dispatch->getDeliveredAt(), $dispatch->getAttemptId()]);
    }

    public function testMarkFailedKeepsTheReason(): void
    {
        $dispatch = $this->queuedDispatch();

        $dispatch->markFailed('SMTP rate limit');

        self::assertSame([MonthlyReminderDispatchStatus::Failed, 'SMTP rate limit'], [$dispatch->getStatus(), $dispatch->getFailureReason()]);
    }

    public function testPrepareForSendQueuesAFailedDispatchAgainForTheNewRecipientAndTime(): void
    {
        $dispatch = $this->queuedDispatch();
        $dispatch->markFailed('SMTP rate limit');
        $requeuedAt = new \DateTimeImmutable('2026-07-02 09:00:00', new \DateTimeZone('Europe/Berlin'));

        $dispatch->prepareForSend('new-owner@example.test', $requeuedAt);

        self::assertSame([MonthlyReminderDispatchStatus::Queued, 'new-owner@example.test', $requeuedAt, null, null], [
            $dispatch->getStatus(),
            $dispatch->getRecipientEmail(),
            $dispatch->getSentAt(),
            $dispatch->getFailureReason(),
            $dispatch->getDeliveredAt(),
        ]);
    }

    public function testMarkSentRecordsTheDeliveryAndClearsAFailure(): void
    {
        $dispatch = $this->queuedDispatch();
        $dispatch->markFailed('SMTP rate limit');
        $deliveredAt = new \DateTimeImmutable('2026-07-01 08:01:00', new \DateTimeZone('Europe/Berlin'));

        $dispatch->markSent($deliveredAt);

        self::assertSame([MonthlyReminderDispatchStatus::Sent, $deliveredAt, null], [$dispatch->getStatus(), $dispatch->getDeliveredAt(), $dispatch->getFailureReason()]);
    }

    public function testStartAttemptReplacesTheAttemptId(): void
    {
        $dispatch = $this->queuedDispatch();
        $dispatch->startAttempt('attempt-1');

        $dispatch->startAttempt('attempt-2');

        self::assertSame('attempt-2', $dispatch->getAttemptId());
    }

    private function queuedDispatch(): MonthlyReminderDispatch
    {
        return new MonthlyReminderDispatch(
            new Hospital(),
            '2026-06',
            MonthlyReminderTrigger::Scheduler->value,
            new \DateTimeImmutable('2026-07-01 08:00:00', new \DateTimeZone('Europe/Berlin')),
            MonthlyReminderDispatchStatus::Queued,
            'owner@example.test',
        );
    }
}
