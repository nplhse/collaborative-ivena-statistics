<?php

declare(strict_types=1);

namespace App\Engagement\Application;

use App\Allocation\Domain\Entity\Hospital;
use App\Engagement\Application\Dto\MonthlyReminderTrigger;
use App\Engagement\Domain\Entity\MonthlyReminderDispatch;
use App\Engagement\Domain\Enum\MonthlyReminderDispatchStatus;
use App\Engagement\Infrastructure\Repository\MonthlyReminderDispatchRepository;
use App\Notification\Application\Contract\NotificationPublisherInterface;
use App\Notification\Application\Preference\RecipientChannelResolver;
use App\Notification\Application\Publishing\NotificationAction;
use App\Notification\Application\Publishing\NotificationRequest;
use App\Notification\Domain\Enum\NotificationChannel;
use App\Shared\Application\Locale\LocaleResolver;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\User\Domain\Entity\User;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Decides whether a hospital's submission reminder is due and records it in `monthly_reminder_dispatch`, one row
 * per hospital, upload period (month, quarter or year by the hospital's rhythm, #2101) and trigger;
 * the reminder itself goes out through the notification system (ADR 016):
 *
 * - every reminder uses `engagement.monthly_reminder` and follows the owner's settings: an owner who
 *   switched the email off gets only the web entry, also when an administrator sends it by hand;
 * - an administrator's reminder is deduplicated per admin action (request id), so a double click sends one.
 */
final readonly class MonthlyReminderSender
{
    private const int MANUAL_LOCK_TTL_SECONDS = 300;

    private const string TIMEZONE = 'Europe/Berlin';

    public function __construct(
        private ReminderPeriodResolver $periodResolver,
        private MonthlyReminderDispatchRepository $dispatchRepository,
        private NotificationPublisherInterface $publisher,
        private RecipientChannelResolver $channelResolver,
        private LocaleResolver $localeResolver,
        private AuditContext $auditContext,
        private LockFactory $lockFactory,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param string|null $requestId identifies one admin action; repeating it (double click, retry) sends nothing new.
     *                               Only used for the admin trigger; a new id is generated when it is missing.
     *
     * @return list<string> validation errors; empty list means queued
     */
    public function sendForHospital(
        Hospital $hospital,
        MonthlyReminderTrigger $trigger,
        ?\DateTimeImmutable $referenceDate = null,
        ?string $requestId = null,
    ): array {
        $owner = $hospital->getOwner();
        $ineligible = MonthlyReminderEligibility::errorFor($hospital);
        if (null !== $ineligible || !$owner instanceof User) {
            return [$ineligible ?? 'monthly_reminder.error.no_owner'];
        }

        if ([] === $this->reminderChannels($owner)) {
            return ['monthly_reminder.error.opted_out'];
        }

        $lock = null;
        if (MonthlyReminderTrigger::Admin === $trigger) {
            $hospitalId = (int) $hospital->getId();
            $since = $this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE))->modify(sprintf('-%d seconds', self::MANUAL_LOCK_TTL_SECONDS));
            if ($this->dispatchRepository->hasRecentDispatchForHospitalAndTrigger($hospitalId, $trigger->value, $since)) {
                return ['monthly_reminder.error.already_sent_recently'];
            }

            $lock = $this->lockFactory->createLock(sprintf('reminder-manual-%d', $hospitalId), self::MANUAL_LOCK_TTL_SECONDS);
            if (!$lock->acquire()) {
                return ['monthly_reminder.error.already_sent_recently'];
            }
        }

        try {
            return $this->sendForHospitalUnlocked($hospital, $owner, $trigger, $referenceDate, $requestId);
        } finally {
            if ($lock instanceof LockInterface && $lock->isAcquired()) {
                $lock->release();
            }
        }
    }

    /**
     * @return list<string> validation errors; empty list means queued
     */
    private function sendForHospitalUnlocked(
        Hospital $hospital,
        User $owner,
        MonthlyReminderTrigger $trigger,
        ?\DateTimeImmutable $referenceDate,
        ?string $requestId,
    ): array {
        $hospitalId = (int) $hospital->getId();
        $referenceDate ??= $this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE));
        // The hospital's rhythm decides the period (#2101, ADR 051): month, quarter or year; monthly without a choice.
        $period = $this->periodResolver->forRhythm($hospital->getSubmissionRhythm(), $referenceDate);
        $dispatchPeriod = $period->uploadKey;

        if (
            MonthlyReminderTrigger::Scheduler === $trigger
            && $this->dispatchRepository->hasActiveDispatchForHospitalPeriodAndTrigger($hospitalId, $dispatchPeriod, $trigger->value)
        ) {
            return ['monthly_reminder.error.already_sent_for_period'];
        }

        // The dispatch keeps the owner's account id, not a copy of the address (ADR 052, section 10).
        $recipientId = $owner->getId();
        $queuedAt = $this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE));
        $dispatch = $this->dispatchRepository->findForHospitalPeriodAndTrigger($hospitalId, $dispatchPeriod, $trigger->value);
        $isRetry = $dispatch instanceof MonthlyReminderDispatch;

        if ($dispatch instanceof MonthlyReminderDispatch) {
            $dispatch->prepareForSend($recipientId, $queuedAt);
        } else {
            $dispatch = new MonthlyReminderDispatch($hospital, $dispatchPeriod, $trigger->value, $queuedAt, MonthlyReminderDispatchStatus::Queued, $recipientId);
        }

        // The notification carries this id, so failures of an earlier attempt never touch this one.
        $attemptId = Uuid::v4()->toRfc4122();
        $dispatch->startAttempt($attemptId);

        // Saving the audited dispatch inside the intent writes the audit entry; an intent alone writes
        // nothing. The entry's entity id is the dispatch id.
        $this->auditContext->beginIntent(AuditEntry::INTENT_HOSPITAL_REMINDER_SENT, [
            'hospital_id' => $hospitalId,
            'owner_id' => $owner->getId(),
            'reporting_period' => $period->reportingKey,
            'trigger' => $trigger->value,
            'owner_locale' => $this->localeResolver->resolveForUser($owner),
        ]);
        try {
            $this->dispatchRepository->save($dispatch);
            $this->publisher->publish(new NotificationRequest(
                type: MonthlyReminderNotificationType::TYPE,
                recipientUserIds: [(int) $owner->getId()],
                deduplicationKey: $this->deduplicationKey($hospitalId, $dispatchPeriod, $trigger, $isRetry, $queuedAt, $requestId),
                parameters: [
                    'hospitalId' => $hospitalId,
                    'hospitalName' => (string) $hospital->getName(),
                    'referenceDate' => $referenceDate->format('Y-m-d'),
                    // The upload period, which the email asks for too (#2137): its first day, and its unit (month,
                    // quarter or year, #2101). Noon avoids a different month after time zone conversion when the
                    // month name is rendered.
                    'period' => $period->uploadStart->setTime(12, 0)->getTimestamp(),
                    'periodUnit' => $period->unit(),
                    'dispatchId' => $dispatch->getId(),
                    'attemptId' => $attemptId,
                ],
                action: new NotificationAction('app_import_new'),
                scopeReferenceId: $hospitalId,
                metadata: ['reference' => sprintf('monthly_reminder_dispatch:%d', (int) $dispatch->getId())],
            ));
        } finally {
            $this->auditContext->endIntent();
        }

        if (!\in_array(NotificationChannel::Email, $this->reminderChannels($owner), true)) {
            // In-app only: there is no email whose events would complete the dispatch.
            $dispatch->markSent($queuedAt);
            $this->dispatchRepository->save($dispatch);
        }

        return [];
    }

    /**
     * Channels of the reminder for the owner; empty when the owner switched it off.
     *
     * @return list<NotificationChannel>
     */
    private function reminderChannels(User $owner): array
    {
        $channels = $this->channelResolver->resolve((int) $owner->getId(), MonthlyReminderNotificationType::TYPE);

        return array_values(array_filter([NotificationChannel::Email, NotificationChannel::InApp], $channels->has(...)));
    }

    /**
     * Scheduled reminders: one per hospital and period (ADR 016); a retry after a failed attempt is a new
     * publication. CLI sends are manual tests and always new. Admin sends: one per admin action.
     */
    private function deduplicationKey(int $hospitalId, string $period, MonthlyReminderTrigger $trigger, bool $isRetry, \DateTimeImmutable $queuedAt, ?string $requestId): string
    {
        return match ($trigger) {
            MonthlyReminderTrigger::Admin => sprintf('%s:%d:manual:%s', MonthlyReminderNotificationType::TYPE, $hospitalId, $requestId ?? Uuid::v4()->toRfc4122()),
            MonthlyReminderTrigger::Cli => sprintf('%s:%d:%s:cli:%s', MonthlyReminderNotificationType::TYPE, $hospitalId, $period, $queuedAt->format('YmdHisu')),
            MonthlyReminderTrigger::Scheduler => $isRetry
                ? sprintf('%s:%d:%s:retry:%s', MonthlyReminderNotificationType::TYPE, $hospitalId, $period, $queuedAt->format('YmdHis'))
                : sprintf('%s:%d:%s', MonthlyReminderNotificationType::TYPE, $hospitalId, $period),
        };
    }
}
