<?php

declare(strict_types=1);

namespace App\Tests\Engagement\Integration\Infrastructure\EventSubscriber;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Engagement\Domain\Entity\MonthlyReminderDispatch;
use App\Engagement\Domain\Enum\MonthlyReminderDispatchStatus;
use App\Notification\Application\Event\NotificationDeliveryFailed;
use App\Notification\Application\Event\NotificationDeliverySent;
use App\Notification\Application\Message\DeliverNotificationMessage;
use App\Notification\Infrastructure\Delivery\DeliveryOutcomeReconciler;
use App\Notification\Infrastructure\Delivery\NotificationDeliveryStatusSubscriber;
use App\Notification\Infrastructure\Delivery\NotificationEmailFactory;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Envelope as MailerEnvelope;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * The dispatch follows the outcome of its notification's delivery (ADR 016, ADR 019): sent when the email went
 * out, failed when it failed for good (also before the mailer), otherwise the dispatch stays queued and blocks the
 * next scheduled attempt. Now is 01.10.2026 08:00 (Berlin); the hourly reconciliation looks at 07:00 to 09:00.
 */
final class MonthlyReminderDeliveryStatusSubscriberTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private const string NOW = '2026-10-01 08:00:00';

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(self::NOW);
    }

    public function testAnAcceptedEmailMarksTheDispatchAsSent(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch, 'queued');

        $this->subscriber()->onSent($this->sentEmail($deliveryId));

        self::assertSame('sent', $this->deliveryStatus($deliveryId));
        self::assertSame([MonthlyReminderDispatchStatus::Sent, null], $this->dispatchState($dispatch));
        self::assertSame(self::NOW, $dispatch->getDeliveredAt()?->format('Y-m-d H:i:s'));
    }

    /**
     * Attempt A is delayed by mailer retries, an admin starts attempt B on the same dispatch, then A's email
     * goes out after all: B is still running and must not be marked as sent by A.
     */
    public function testALateSuccessOfAnEarlierAttemptLeavesTheCurrentAttemptAlone(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryOfA = $this->reminderDelivery($owner, $hospital, $dispatch, 'queued', 'attempt-a');
        $dispatch->startAttempt('attempt-b');
        $this->entityManager()->flush();

        $this->subscriber()->onSent($this->sentEmail($deliveryOfA));

        self::assertSame('sent', $this->deliveryStatus($deliveryOfA));
        self::assertSame([MonthlyReminderDispatchStatus::Queued, null], $this->dispatchState($dispatch), 'attempt B is still running');
    }

    public function testDispatchesFromBeforeAttemptIdsMatchNotificationsWithoutOne(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = new MonthlyReminderDispatch($hospital, '2026-09', 'scheduler', new \DateTimeImmutable('2026-10-01 07:00:00'), MonthlyReminderDispatchStatus::Queued, 'owner@example.test');
        $this->entityManager()->persist($dispatch);
        $this->entityManager()->flush();
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch, 'queued', null);

        $this->subscriber()->onSent($this->sentEmail($deliveryId));

        self::assertSame(MonthlyReminderDispatchStatus::Sent, $this->dispatchState($dispatch)[0]);
    }

    public function testASuccessForAnotherHospitalLeavesTheDispatchAlone(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $this->otherHospital(), $dispatch, 'queued');

        $this->subscriber()->onSent($this->sentEmail($deliveryId));

        self::assertSame([MonthlyReminderDispatchStatus::Queued, null], $this->dispatchState($dispatch));
    }

    public function testASuccessOfAnotherNotificationTypeLeavesTheDispatchAlone(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch, 'queued', 'attempt-a', 'import.completed');

        $this->subscriber()->onSent($this->sentEmail($deliveryId));

        self::assertSame([MonthlyReminderDispatchStatus::Queued, null], $this->dispatchState($dispatch));
    }

    /**
     * The email is out, so a failing dispatch update must not fail the mail job (Messenger would send it again).
     */
    public function testAFailingSuccessUpdateKeepsTheDeliverySentAndTheDispatchQueued(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch, 'queued');
        $this->failNextAnnouncement(NotificationDeliverySent::class);

        $this->subscriber()->onSent($this->sentEmail($deliveryId));

        self::assertSame('sent', $this->deliveryStatus($deliveryId));
        self::assertSame(MonthlyReminderDispatchStatus::Queued, $this->dispatchState($dispatch)[0]);
    }

    public function testReconciliationCompletesTheDispatchWhenTheSuccessCouldNotBeRecorded(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch, 'queued');
        $this->failNextAnnouncement(NotificationDeliverySent::class);
        $this->subscriber()->onSent($this->sentEmail($deliveryId));

        $announced = $this->reconcile();

        self::assertSame(1, $announced);
        self::assertSame(MonthlyReminderDispatchStatus::Sent, $this->dispatchState($dispatch)[0]);
        self::assertEmailCount(0);
    }

    public function testDisabledRecipientFailsTheDispatchBeforeTheMailer(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch);
        $owner->setIsEnabled(false);
        $this->entityManager()->flush();

        $this->deliver($deliveryId);

        self::assertEmailCount(0);
        self::assertSame('failed', $this->deliveryStatus($deliveryId));
        self::assertSame([MonthlyReminderDispatchStatus::Failed, 'notification_delivery:recipient_unavailable'], $this->dispatchState($dispatch));
    }

    /**
     * The failure is recorded in the audit log (#1173) with the dispatch, its hospital, the reporting month (the
     * month before the dispatch's upload month 2026-09) and the reason code.
     */
    public function testAFailedDeliveryIsRecordedInTheAuditLog(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch);
        $owner->setIsEnabled(false);
        $this->entityManager()->flush();

        $this->deliver($deliveryId);

        self::assertSame([[
            'action' => 'update',
            'entity_class' => MonthlyReminderDispatch::class,
            'outcome' => 'failed',
            'changes' => [
                'status' => ['old' => 'queued', 'new' => 'failed'],
                'failureReason' => ['old' => null, 'new' => 'notification_delivery:recipient_unavailable'],
            ],
            'intent_metadata' => [
                'hospital_id' => $hospital->getId(),
                'reporting_period' => '2026-08',
                'reason' => 'recipient_unavailable',
            ],
        ]], $this->failureEntries($dispatch));
    }

    public function testTheReconciliationAnnouncesARecordedFailureAgainWithoutASecondAuditEntry(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch);
        $owner->setIsEnabled(false);
        $this->entityManager()->flush();
        $this->deliver($deliveryId);

        $announced = $this->reconcile();

        self::assertSame(1, $announced);
        self::assertCount(1, $this->failureEntries($dispatch), 'a repeated announcement changes nothing and writes nothing');
    }

    public function testARetryOfTheDeliveryJobLeavesTheDispatchQueued(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch);
        $retry = $this->jobFailure($deliveryId, 'database hiccup');
        $retry->setForRetry();

        $this->subscriber()->onMessageFailed($retry);

        self::assertSame([MonthlyReminderDispatchStatus::Queued, null], $this->dispatchState($dispatch), 'a retry follows: not failed yet');
        self::assertSame('pending', $this->deliveryStatus($deliveryId));
        self::assertSame([], $this->failureEntries($dispatch), 'a retry follows: nothing to record yet');
    }

    public function testADeliveryJobOutOfRetriesFailsTheDispatch(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch);

        $this->subscriber()->onMessageFailed($this->jobFailure($deliveryId, 'still broken'));

        self::assertSame([MonthlyReminderDispatchStatus::Failed, 'notification_delivery:delivery_job_failed'], $this->dispatchState($dispatch));
        self::assertSame(['delivery_job_failed'], array_column(array_column($this->failureEntries($dispatch), 'intent_metadata'), 'reason'));
    }

    public function testAFailureForAnotherHospitalLeavesTheDispatchAlone(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $this->otherHospital(), $dispatch);

        $this->subscriber()->onMessageFailed($this->jobFailure($deliveryId, 'broken'));

        self::assertSame([MonthlyReminderDispatchStatus::Queued, null], $this->dispatchState($dispatch), 'another hospital in the notification: not this dispatch');
        self::assertSame([], $this->failureEntries($dispatch), 'no dispatch changed: no audit entry');
    }

    public function testAFailureLeavesACompletedDispatchAlone(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $sentDispatch = $this->dispatch($hospital, MonthlyReminderDispatchStatus::Sent, '2026-08');
        $deliveryId = $this->reminderDelivery($owner, $hospital, $sentDispatch);

        $this->subscriber()->onMessageFailed($this->jobFailure($deliveryId, 'broken'));

        self::assertSame(MonthlyReminderDispatchStatus::Sent, $this->dispatchState($sentDispatch)[0], 'a completed dispatch stays as it is');
        self::assertSame([], $this->failureEntries($sentDispatch));
    }

    /**
     * Failing to record the reminder rolls back the delivery's failure too, so the job can run again as a whole.
     */
    public function testAFailingReminderUpdateRollsBackTheDeliveryFailure(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch);
        $owner->setIsEnabled(false);
        $this->entityManager()->flush();
        $this->failNextAnnouncement();

        $this->deliverExpectingFailure($deliveryId);

        self::assertSame('pending', $this->deliveryStatus($deliveryId), 'rolled back: the job can run again');
        self::assertSame([MonthlyReminderDispatchStatus::Queued, null], $this->dispatchState($dispatch));
        self::assertSame([], $this->failureEntries($dispatch), 'the audit entry rolls back with the failure');
    }

    public function testTheRetryAfterAFailingReminderUpdateRecordsBothWithoutSending(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch);
        $owner->setIsEnabled(false);
        $this->entityManager()->flush();
        $this->failNextAnnouncement();
        $this->deliverExpectingFailure($deliveryId);

        $this->deliver($deliveryId);

        self::assertEmailCount(0);
        self::assertSame('failed', $this->deliveryStatus($deliveryId));
        self::assertSame([MonthlyReminderDispatchStatus::Failed, 'notification_delivery:recipient_unavailable'], $this->dispatchState($dispatch));
        self::assertCount(1, $this->failureEntries($dispatch));
    }

    /**
     * When Messenger gives up a job it does not retry it; the delivery keeps its final state.
     */
    public function testAFailingFinalFailureUpdateKeepsTheDeliveryFailedAndTheDispatchQueued(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch, 'queued');
        $this->failNextAnnouncement();

        $this->subscriber()->onMessageFailed($this->jobFailure($deliveryId, 'gave up'));

        self::assertSame('failed', $this->deliveryStatus($deliveryId), 'the final state is kept');
        self::assertSame(MonthlyReminderDispatchStatus::Queued, $this->dispatchState($dispatch)[0]);
    }

    public function testTheReconciliationSkipsAFailingProducer(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch, 'queued');
        $this->failNextAnnouncement();
        $this->subscriber()->onMessageFailed($this->jobFailure($deliveryId, 'gave up'));
        $this->failNextAnnouncement();

        $announced = $this->reconcile();

        self::assertSame(0, $announced, 'a failing producer is logged and skipped');
        self::assertSame(MonthlyReminderDispatchStatus::Queued, $this->dispatchState($dispatch)[0]);
    }

    /**
     * The hourly reconciliation records the reminder's failure later, without sending anything again.
     */
    public function testReconciliationCatchesUpWhenTheFinalFailureCouldNotBeRecorded(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryId = $this->reminderDelivery($owner, $hospital, $dispatch, 'queued');
        $this->failNextAnnouncement();
        $this->subscriber()->onMessageFailed($this->jobFailure($deliveryId, 'gave up'));

        $announced = $this->reconcile();

        self::assertSame(1, $announced);
        self::assertSame([MonthlyReminderDispatchStatus::Failed, 'notification_delivery:delivery_job_failed'], $this->dispatchState($dispatch));
        self::assertCount(1, $this->failureEntries($dispatch), 'recorded when the reconciliation records the failure');
        self::assertEmailCount(0);
        self::assertSame('failed', $this->deliveryStatus($deliveryId), 'nothing is sent again');
    }

    public function testTheReconciliationOfAnEarlierAttemptsFailureLeavesTheCurrentAttemptAlone(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $this->reminderDelivery($owner, $hospital, $dispatch, 'failed', 'attempt-a');
        $dispatch->startAttempt('attempt-b');
        $this->entityManager()->flush();

        $announced = $this->reconcile();

        self::assertSame(1, $announced, 'the failure of attempt A is announced');
        self::assertSame([MonthlyReminderDispatchStatus::Queued, null], $this->dispatchState($dispatch), 'attempt B is still running');
        self::assertSame([], $this->failureEntries($dispatch));
    }

    public function testALateJobFailureOfAnEarlierAttemptLeavesTheCurrentAttemptAlone(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $earlier = $this->reminderDelivery($owner, $hospital, $dispatch, 'failed', 'attempt-a');
        $dispatch->startAttempt('attempt-b');
        $this->entityManager()->flush();

        $this->subscriber()->onMessageFailed($this->jobFailure($earlier, 'late'));

        self::assertSame([MonthlyReminderDispatchStatus::Queued, null], $this->dispatchState($dispatch), 'attempt B is still running');
        self::assertSame([], $this->failureEntries($dispatch));
    }

    /**
     * Attempt A's email is retried by the mailer, attempt B starts on the same dispatch, then the mailer gives
     * A up for good: the failure belongs to A and must not fail B.
     */
    public function testALateMailerFailureOfAnEarlierAttemptLeavesTheCurrentAttemptAlone(): void
    {
        [$owner, $hospital] = $this->ownerWithHospital();
        $dispatch = $this->dispatch($hospital);
        $deliveryOfA = $this->reminderDelivery($owner, $hospital, $dispatch, 'queued', 'attempt-a');
        $dispatch->startAttempt('attempt-b');
        $this->entityManager()->flush();
        $email = new Email();
        $email->getHeaders()->addTextHeader(NotificationEmailFactory::DELIVERY_ID_HEADER, (string) $deliveryOfA);

        $this->subscriber()->onMessageFailed(
            new WorkerMessageFailedEvent(new Envelope(new SendEmailMessage($email)), 'async_mail', new \RuntimeException('550 mailbox unavailable')),
        );

        self::assertSame('failed', $this->deliveryStatus($deliveryOfA), 'attempt A failed for good');
        self::assertSame([MonthlyReminderDispatchStatus::Queued, null], $this->dispatchState($dispatch), 'attempt B is still running');
        self::assertSame([], $this->failureEntries($dispatch), 'attempt B did not fail');
    }

    private function deliver(int $deliveryId): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeliverNotificationMessage($deliveryId));
    }

    private function deliverExpectingFailure(int $deliveryId): void
    {
        try {
            $this->deliver($deliveryId);
        } catch (HandlerFailedException) {
            return;
        }

        self::fail('The failing reminder update must fail the delivery job.');
    }

    private function jobFailure(int $deliveryId, string $error): WorkerMessageFailedEvent
    {
        return new WorkerMessageFailedEvent(new Envelope(new DeliverNotificationMessage($deliveryId)), 'async_priority_low', new \RuntimeException($error));
    }

    private function reconcile(): int
    {
        return $this->reconciler()->reconcile(new \DateTimeImmutable('2026-10-01 07:00:00'), new \DateTimeImmutable('2026-10-01 09:00:00'));
    }

    private function otherHospital(): Hospital
    {
        return HospitalFactory::createOne(['owner' => UserFactory::new(['email' => 'other-owner@example.test'])]);
    }

    /**
     * @param class-string $event
     */
    private function failNextAnnouncement(string $event = NotificationDeliveryFailed::class): void
    {
        $failed = false;
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            $event,
            static function () use (&$failed): void {
                if (!$failed) {
                    $failed = true;

                    throw new \RuntimeException('database briefly gone');
                }
            },
            100,
        );
    }

    /**
     * @return array{User, Hospital}
     */
    private function ownerWithHospital(): array
    {
        $owner = UserFactory::createOne(['email' => 'reminder-owner@example.test', 'isVerified' => true]);
        $hospital = HospitalFactory::createOne(['owner' => $owner, 'isParticipating' => true]);

        return [$owner, $hospital];
    }

    private function dispatch(Hospital $hospital, MonthlyReminderDispatchStatus $status = MonthlyReminderDispatchStatus::Queued, string $period = '2026-09'): MonthlyReminderDispatch
    {
        $dispatch = new MonthlyReminderDispatch($hospital, $period, 'scheduler', new \DateTimeImmutable('2026-10-01 07:00:00'), $status, 'owner@example.test');
        $dispatch->startAttempt('attempt-a');
        $this->entityManager()->persist($dispatch);
        $this->entityManager()->flush();

        return $dispatch;
    }

    private function reminderDelivery(User $owner, Hospital $hospital, MonthlyReminderDispatch $dispatch, string $status = 'pending', ?string $attemptId = 'attempt-a', string $type = 'engagement.monthly_reminder'): int
    {
        $notification = NotificationFactory::createOne([
            'recipient' => $owner,
            'type' => $type,
            'titleKey' => 'engagement.monthly_reminder.title',
            'messageKey' => 'engagement.monthly_reminder.message',
            'inAppVisible' => false,
            'parameters' => ['hospitalId' => $hospital->getId(), 'hospitalName' => 'Klinikum', 'referenceDate' => '2026-10-01', 'period' => 1788264000, 'dispatchId' => $dispatch->getId(), 'attemptId' => $attemptId],
        ]);

        return (int) $this->connection()->fetchOne(
            "INSERT INTO notification_delivery (notification_id, channel, status, attempt_count, created_at, status_changed_at) VALUES (?, 'email', ?, 0, ?, ?) RETURNING id",
            [$notification->getId(), $status, '2026-10-01 07:30:00', '2026-10-01 07:30:00'],
        );
    }

    private function sentEmail(int $deliveryId): SentMessageEvent
    {
        $email = new Email()->from('no-reply@example.test')->to('owner@example.test')->subject('Reminder')->text('Reminder body');
        $email->getHeaders()->addTextHeader(NotificationEmailFactory::DELIVERY_ID_HEADER, (string) $deliveryId);

        return new SentMessageEvent(new SentMessage($email, new MailerEnvelope(new Address('no-reply@example.test'), [new Address('owner@example.test')])));
    }

    private function subscriber(): NotificationDeliveryStatusSubscriber
    {
        return self::getContainer()->get(NotificationDeliveryStatusSubscriber::class);
    }

    private function reconciler(): DeliveryOutcomeReconciler
    {
        return self::getContainer()->get(DeliveryOutcomeReconciler::class);
    }

    private function deliveryStatus(int $deliveryId): string
    {
        return (string) $this->connection()->fetchOne('SELECT status FROM notification_delivery WHERE id = ?', [$deliveryId]);
    }

    /**
     * @return array{MonthlyReminderDispatchStatus, string|null}
     */
    private function dispatchState(MonthlyReminderDispatch $dispatch): array
    {
        $this->entityManager()->refresh($dispatch);

        return [$dispatch->getStatus(), $dispatch->getFailureReason()];
    }

    /**
     * Audit entries of failed deliveries of the dispatch, oldest first.
     *
     * @return list<array{action: string, entity_class: string, outcome: string|null, changes: array<string, mixed>, intent_metadata: array<string, mixed>}>
     */
    private function failureEntries(MonthlyReminderDispatch $dispatch): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT action, entity_class, outcome, changes, metadata FROM audit_log WHERE intent = ? AND entity_id = ? ORDER BY id',
            [AuditEntry::INTENT_HOSPITAL_REMINDER_FAILED, (string) $dispatch->getId()],
        );

        return array_map(static function (array $row): array {
            /** @var array<string, mixed> $changes */
            $changes = json_decode((string) $row['changes'], true, flags: \JSON_THROW_ON_ERROR);
            /** @var array{intent_metadata?: array<string, mixed>} $metadata */
            $metadata = json_decode((string) $row['metadata'], true, flags: \JSON_THROW_ON_ERROR);

            return [
                'action' => (string) $row['action'],
                'entity_class' => (string) $row['entity_class'],
                'outcome' => null === $row['outcome'] ? null : (string) $row['outcome'],
                'changes' => $changes,
                'intent_metadata' => $metadata['intent_metadata'] ?? [],
            ];
        }, $rows);
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
