<?php

declare(strict_types=1);

namespace App\Tests\Engagement\Integration\Application;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Engagement\Application\Dto\MonthlyReminderTrigger;
use App\Engagement\Application\MonthlyReminderNotificationType;
use App\Engagement\Application\MonthlyReminderSender;
use App\Engagement\Domain\Entity\MonthlyReminderDispatch;
use App\Engagement\Domain\Enum\MonthlyReminderDispatchStatus;
use App\Engagement\Infrastructure\Repository\MonthlyReminderDispatchRepository;
use App\Notification\Infrastructure\Delivery\NotificationEmailFactory;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Notification\NotificationPreferenceTestState;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Now is 01.07.2026 08:00 (Berlin, the kernel's time zone), so the reminder asks for the uploads of June (dispatch period 2026-06, reporting
 * period 2026-05). Which hospitals can get a reminder at all is tested in MonthlyReminderEligibilityTest.
 */
final class MonthlyReminderSenderTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;
    use MailerAssertionsTrait;

    private const string NOW = '2026-07-01 08:00:00';

    private MonthlyReminderSender $sender;

    private MonthlyReminderDispatchRepository $dispatches;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(self::NOW);
        $this->sender = self::getContainer()->get(MonthlyReminderSender::class);
        $this->dispatches = self::getContainer()->get(MonthlyReminderDispatchRepository::class);
    }

    #[DataProvider('provideTriggers')]
    public function testOwnersWhoSwitchedTheReminderOffGetNothing(MonthlyReminderTrigger $trigger): void
    {
        $owner = $this->createOwner();
        $this->preferences()->switchOff($owner, MonthlyReminderNotificationType::TYPE);
        $hospital = $this->createHospital($owner);

        $errors = $this->sender->sendForHospital($hospital, $trigger);

        self::assertSame(['monthly_reminder.error.opted_out'], $errors);
        self::assertEmailCount(0);
    }

    /**
     * @return iterable<string, array{MonthlyReminderTrigger}>
     */
    public static function provideTriggers(): iterable
    {
        yield 'scheduler' => [MonthlyReminderTrigger::Scheduler];
        yield 'command line' => [MonthlyReminderTrigger::Cli];
        yield 'administrator' => [MonthlyReminderTrigger::Admin];
    }

    public function testReturnsTheEligibilityErrorAndWritesNoDispatch(): void
    {
        $hospital = $this->createHospital($this->createOwner(), participating: false);

        $errors = $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Scheduler);

        self::assertSame(['monthly_reminder.error.not_participating'], $errors);
        self::assertNull($this->dispatchOf($hospital, MonthlyReminderTrigger::Scheduler));
    }

    public function testAdminReminderToAnOwnerWithoutEmailIsOnlyAWebEntry(): void
    {
        $owner = $this->createWebOnlyOwner();
        $hospital = $this->createHospital($owner);

        $errors = $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Admin);

        self::assertSame([], $errors);
        self::assertEmailCount(0);
        self::assertSame(['engagement.monthly_reminder'], $this->connection()->fetchFirstColumn(
            'SELECT type FROM notification WHERE recipient_id = ? AND in_app_visible = true',
            [$owner->getId()],
        ));
    }

    public function testOwnersWhoOnlyKeepTheInAppEntryGetNoEmailAndTheDispatchIsCompleted(): void
    {
        $hospital = $this->createHospital($this->createWebOnlyOwner());

        $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Scheduler);

        self::assertEmailCount(0);
        self::assertSame(MonthlyReminderDispatchStatus::Sent, $this->dispatchOf($hospital, MonthlyReminderTrigger::Scheduler)?->getStatus(), 'nothing else would complete the dispatch');
    }

    public function testAdminTriggerReturnsErrorWhenManualLockIsAlreadyHeld(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        $lock = self::getContainer()->get(LockFactory::class)->createLock(sprintf('reminder-manual-%d', (int) $hospital->getId()));
        $lock->acquire();

        $errors = $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Admin);

        $lock->release();
        self::assertSame(['monthly_reminder.error.already_sent_recently'], $errors);
    }

    public function testAdminTriggerReturnsErrorWhenAlreadySentRecently(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Admin);
        self::mockTime('2026-07-01 08:04:59');

        $errors = $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Admin);

        self::assertSame(['monthly_reminder.error.already_sent_recently'], $errors);
    }

    public function testRepeatingAnAdminActionAfterTheGuardSendsNothingNew(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Admin, requestId: 'b3c4a1f0-0000-4000-8000-000000000001');
        self::mockTime('2026-07-01 08:10:00');

        $errors = $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Admin, requestId: 'b3c4a1f0-0000-4000-8000-000000000001');

        self::assertSame([], $errors);
        self::assertEmailCount(1, message: 'the same admin action (double click, retry) sends nothing new');
    }

    public function testANewAdminActionAfterTheGuardSendsAnotherReminderOfTheSameType(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Admin, requestId: 'b3c4a1f0-0000-4000-8000-000000000001');
        self::mockTime('2026-07-01 08:10:00');

        $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Admin, requestId: 'b3c4a1f0-0000-4000-8000-000000000002');

        self::assertEmailCount(2);
        self::assertSame(['engagement.monthly_reminder', 'engagement.monthly_reminder'], $this->connection()->fetchFirstColumn('SELECT type FROM notification ORDER BY id'), 'admin sends use the regular reminder type');
    }

    public function testSchedulerSendPersistsASentDispatchForTheUploadMonth(): void
    {
        $hospital = $this->createHospital($this->createOwner());

        $errors = $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Scheduler);

        self::assertSame([], $errors);
        $dispatch = $this->dispatchOf($hospital, MonthlyReminderTrigger::Scheduler);
        self::assertNotNull($dispatch);
        self::assertSame(['2026-06', 'scheduler', MonthlyReminderDispatchStatus::Sent], [$dispatch->getReportingPeriod(), $dispatch->getTrigger(), $dispatch->getStatus()]);
        self::assertSame('2026-07-01T08:00:00+02:00', $dispatch->getDeliveredAt()?->format('c'));
    }

    public function testAReferenceDateChoosesTheUploadMonth(): void
    {
        $hospital = $this->createHospital($this->createOwner());

        $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Scheduler, new \DateTimeImmutable('2026-03-02 08:00:00', new \DateTimeZone('Europe/Berlin')));

        self::assertSame(['2026-02'], $this->connection()->fetchFirstColumn('SELECT reporting_period FROM monthly_reminder_dispatch'));
    }

    /**
     * The hospital's rhythm chooses the period (#2101): on 1 July 2026 a quarterly hospital is asked for the second
     * quarter (reporting period Q1), on 4 January 2027 a yearly one for 2026 (reporting period 2025). The
     * notification names the first day of the upload period and its unit; the in-app text names the period.
     *
     * @return iterable<string, array{SubmissionRhythm, string, string, string, string, string, string}>
     */
    public static function rhythmPeriods(): iterable
    {
        yield 'quarterly' => [SubmissionRhythm::Quarterly, '2026-07-01 08:00:00', '2026-Q2', '2026-Q1', '2026-04-01', 'quarter', 'Bitte laden Sie die Zuweisungen für 2. Quartal 2026 hoch.'];
        yield 'yearly' => [SubmissionRhythm::Yearly, '2027-01-04 08:00:00', '2026', '2025', '2026-01-01', 'year', 'Bitte laden Sie die Zuweisungen für 2026 hoch.'];
        yield 'monthly' => [SubmissionRhythm::Monthly, '2026-07-01 08:00:00', '2026-06', '2026-05', '2026-06-01', 'month', 'Bitte laden Sie die Zuweisungen für Juni 2026 hoch.'];
    }

    #[DataProvider('rhythmPeriods')]
    public function testTheRhythmChoosesTheDispatchPeriod(SubmissionRhythm $rhythm, string $reference, string $uploadKey, string $reportingKey, string $periodStart, string $unit, string $inAppMessage): void
    {
        $owner = $this->createOwner();
        $hospital = HospitalFactory::createOne(['owner' => $owner, 'isParticipating' => true, 'submissionRhythm' => $rhythm]);

        $errors = $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Scheduler, new \DateTimeImmutable($reference, new \DateTimeZone('Europe/Berlin')));

        self::assertSame([], $errors);
        self::assertSame([$uploadKey], $this->connection()->fetchFirstColumn('SELECT reporting_period FROM monthly_reminder_dispatch'));
        $metadata = json_decode((string) $this->connection()->fetchOne(
            'SELECT metadata FROM audit_log WHERE intent = ? ORDER BY id LIMIT 1',
            [AuditEntry::INTENT_HOSPITAL_REMINDER_SENT],
        ), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($metadata);
        self::assertSame($reportingKey, $metadata['intent_metadata']['reporting_period'] ?? null);
        $parameters = json_decode((string) $this->connection()->fetchOne('SELECT parameters FROM notification WHERE recipient_id = ?', [$owner->getId()]), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($parameters);
        self::assertSame(
            [$periodStart.' 12:00', $unit],
            [new \DateTimeImmutable('@'.$parameters['period'])->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i'), $parameters['periodUnit']],
        );
        // The in-app entry names the period by its unit (#2101).
        self::assertSame($inAppMessage, self::getContainer()->get(TranslatorInterface::class)->trans('engagement.monthly_reminder.message', $parameters, 'notification', 'de'));
    }

    public function testSchedulerTriggerReturnsErrorWhenAlreadySentForPeriod(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Scheduler);

        $errors = $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Scheduler);

        self::assertSame(['monthly_reminder.error.already_sent_for_period'], $errors);
    }

    public function testAdminTriggerCanResendDespiteExistingSchedulerDispatch(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Scheduler);

        $errors = $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Admin);

        self::assertSame([], $errors);
        self::assertNotNull($this->dispatchOf($hospital, MonthlyReminderTrigger::Scheduler));
        self::assertSame(MonthlyReminderDispatchStatus::Sent, $this->dispatchOf($hospital, MonthlyReminderTrigger::Admin)?->getStatus());
    }

    public function testSendWritesAnAuditEntryForTheReminder(): void
    {
        $hospital = $this->createHospital($this->createOwner());

        $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Scheduler);

        $dispatch = $this->dispatchOf($hospital, MonthlyReminderTrigger::Scheduler);
        self::assertNotNull($dispatch);
        /** @var list<array{action: string, entity_class: string, entity_id: ?string, metadata: string}> $entries */
        $entries = $this->connection()->fetchAllAssociative(
            'SELECT action, entity_class, entity_id, metadata FROM audit_log WHERE intent = :intent ORDER BY id',
            ['intent' => AuditEntry::INTENT_HOSPITAL_REMINDER_SENT],
        );
        self::assertNotEmpty($entries, 'an intent alone writes nothing; the audited dispatch must be saved inside it');
        self::assertSame(['create', MonthlyReminderDispatch::class, (string) $dispatch->getId()], [$entries[0]['action'], $entries[0]['entity_class'], $entries[0]['entity_id']]);
        /** @var array{intent_metadata: array<string, mixed>} $metadata */
        $metadata = json_decode($entries[0]['metadata'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([(int) $hospital->getId(), '2026-05'], [$metadata['intent_metadata']['hospital_id'], $metadata['intent_metadata']['reporting_period']]);
    }

    public function testSchedulerRetryReusesFailedDispatchRecord(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Scheduler);
        $dispatch = $this->dispatchOf($hospital, MonthlyReminderTrigger::Scheduler);
        self::assertNotNull($dispatch);
        $dispatch->markFailed('SMTP rate limit');
        $this->dispatches->save($dispatch);

        $errors = $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Scheduler);

        self::assertSame([], $errors);
        $retried = $this->dispatches->find((int) $dispatch->getId());
        self::assertSame([MonthlyReminderDispatchStatus::Sent, null], [$retried?->getStatus(), $retried?->getFailureReason()]);
    }

    public function testReminderGoesOutAsNotificationEmailAndCompletesTheDispatch(): void
    {
        $hospital = $this->createHospital($this->createOwner());

        $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Scheduler);

        self::assertEmailCount(1);
        $email = $this->reminderEmail();
        $dispatch = $this->dispatchOf($hospital, MonthlyReminderTrigger::Scheduler);
        self::assertNotNull($dispatch);
        self::assertNotNull($email->getHeaders()->get(NotificationEmailFactory::DELIVERY_ID_HEADER));
        self::assertSame(MonthlyReminderDispatchStatus::Sent, $dispatch->getStatus(), 'the delivery events complete the dispatch');
        $row = $this->connection()->fetchAssociative(
            'SELECT type, in_app_visible, scope_reference_id, parameters FROM notification WHERE recipient_id = ?',
            [$hospital->getOwner()?->getId()],
        );
        self::assertIsArray($row);
        self::assertSame(['engagement.monthly_reminder', false, $hospital->getId()], [$row['type'], (bool) $row['in_app_visible'], $row['scope_reference_id']]);
        $parameters = json_decode((string) $row['parameters'], true);
        self::assertIsArray($parameters);
        self::assertSame(['2026-07-01', $dispatch->getId()], [$parameters['referenceDate'], $parameters['dispatchId']]);
        self::assertNotNull($dispatch->getAttemptId());
        self::assertSame($dispatch->getAttemptId(), $parameters['attemptId'], 'the notification names the send attempt');
        self::assertNull($email->getHeaders()->get('X-COIS-Monthly-Reminder-Dispatch-Id'), 'the email no longer carries the dispatch');
    }

    /**
     * The inbox entry names the upload month (June), like the email, not the reporting month May (#2137).
     */
    #[DataProvider('provideInAppMessages')]
    public function testInAppEntryAsksForTheUploadMonth(string $locale, string $message): void
    {
        $hospital = $this->createHospital($this->createWebOnlyOwner());

        $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Scheduler);

        $parameters = json_decode((string) $this->connection()->fetchOne(
            'SELECT parameters FROM notification WHERE recipient_id = ?',
            [$hospital->getOwner()?->getId()],
        ), true);
        self::assertIsArray($parameters);
        self::assertSame($message, self::getContainer()->get(TranslatorInterface::class)->trans('engagement.monthly_reminder.message', $parameters, 'notification', $locale));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInAppMessages(): iterable
    {
        yield 'English' => ['en', 'Please upload the allocations of June 2026.'];
        yield 'German' => ['de', 'Bitte laden Sie die Zuweisungen für Juni 2026 hoch.'];
    }

    #[DataProvider('provideLocales')]
    public function testSendUsesTheOwnersLocale(string $locale, string $subject): void
    {
        $hospital = $this->createHospital($this->createOwner(['locale' => $locale]));

        $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Admin);

        self::assertEmailCount(1);
        $email = $this->reminderEmail();
        self::assertSame($locale, $email->getLocale());
        self::assertEmailSubjectContains($email, $subject);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLocales(): iterable
    {
        yield 'German' => ['de', 'Monatsübersicht'];
        yield 'English' => ['en', 'Monthly overview'];
    }

    public function testCliSendsAreAlwaysNewPublications(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Cli);
        self::mockTime('2026-07-01 08:00:01'); // the publication key holds the send time

        $errors = $this->sender->sendForHospital($hospital, MonthlyReminderTrigger::Cli);

        self::assertSame([], $errors);
        self::assertEmailCount(2);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createOwner(array $attributes = []): User
    {
        return UserFactory::createOne($attributes + ['email' => 'reminder-owner@example.test', 'isVerified' => true]);
    }

    /**
     * Email switched off, web entry switched on.
     */
    private function createWebOnlyOwner(): User
    {
        $owner = $this->createOwner();
        $this->preferences()->switchOff($owner, MonthlyReminderNotificationType::TYPE);
        $this->preferences()->switchOn($owner, MonthlyReminderNotificationType::TYPE, 'in_app');

        return $owner;
    }

    private function createHospital(User $owner, bool $participating = true): Hospital
    {
        return HospitalFactory::createOne(['owner' => $owner, 'isParticipating' => $participating]);
    }

    private function dispatchOf(Hospital $hospital, MonthlyReminderTrigger $trigger): ?MonthlyReminderDispatch
    {
        return $this->dispatches->findForHospitalPeriodAndTrigger((int) $hospital->getId(), '2026-06', $trigger->value);
    }

    private function reminderEmail(): TemplatedEmail
    {
        $email = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $email);

        return $email;
    }

    private function preferences(): NotificationPreferenceTestState
    {
        return new NotificationPreferenceTestState($this->connection());
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
