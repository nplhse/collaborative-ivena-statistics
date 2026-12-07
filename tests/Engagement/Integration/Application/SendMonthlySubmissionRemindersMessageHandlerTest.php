<?php

declare(strict_types=1);

namespace App\Tests\Engagement\Integration\Application;

use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Engagement\Application\Dto\MonthlyReminderTrigger;
use App\Engagement\Application\Message\SendMonthlySubmissionRemindersMessage;
use App\Engagement\Application\MessageHandler\SendMonthlySubmissionRemindersMessageHandler;
use App\Engagement\Application\MonthlyReminderNotificationType;
use App\Engagement\Infrastructure\Repository\MonthlyReminderDispatchRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Notification\NotificationPreferenceTestState;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Lock\LockFactory;

final class SendMonthlySubmissionRemindersMessageHandlerTest extends DatabaseKernelTestCase
{
    public function testHandlerSkipsWhenBatchLockIsAlreadyHeld(): void
    {
        self::bootKernel();
        $lock = self::getContainer()->get(LockFactory::class)->createLock('monthly-submission-reminder');
        self::assertTrue($lock->acquire());

        try {
            $handler = self::getContainer()->get(SendMonthlySubmissionRemindersMessageHandler::class);
            $handler(new SendMonthlySubmissionRemindersMessage(
                new \DateTimeImmutable('2026-07-01 08:00:00', new \DateTimeZone('Europe/Berlin')),
            ));
            self::assertTrue($lock->isAcquired());
        } finally {
            $lock->release();
        }
    }

    public function testHandlerSkipsWhenNotFirstWorkingDay(): void
    {
        self::bootKernel();

        $eligibleOwner = UserFactory::createOne([
            'email' => sprintf('batch-skip-%s@example.test', bin2hex(random_bytes(4))),
            'isVerified' => true,
        ]);
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'owner' => $eligibleOwner,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'isParticipating' => true,
        ]);

        $handler = self::getContainer()->get(SendMonthlySubmissionRemindersMessageHandler::class);
        $handler(new SendMonthlySubmissionRemindersMessage(
            new \DateTimeImmutable('2026-06-02 08:00:00', new \DateTimeZone('Europe/Berlin')),
        ));

        self::assertFalse(self::getContainer()->get(MonthlyReminderDispatchRepository::class)->existsForHospitalPeriodAndTrigger(
            (int) $hospital->getId(),
            '2026-05',
            MonthlyReminderTrigger::Scheduler->value,
        ));
    }

    public function testHandlerProcessesParticipatingHospitalsOnFirstWorkingDay(): void
    {
        self::bootKernel();

        $optedOutOwner = UserFactory::createOne([
            'email' => sprintf('batch-skipped-%s@example.test', bin2hex(random_bytes(4))),
            'isVerified' => true,
        ]);
        new NotificationPreferenceTestState(self::getContainer()->get(Connection::class))
            ->switchOff($optedOutOwner, MonthlyReminderNotificationType::TYPE);
        $eligibleOwner = UserFactory::createOne([
            'email' => sprintf('batch-sent-%s@example.test', bin2hex(random_bytes(4))),
            'isVerified' => true,
        ]);
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $skippedHospital = HospitalFactory::createOne([
            'owner' => $optedOutOwner,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'isParticipating' => true,
        ]);
        $eligibleHospital = HospitalFactory::createOne([
            'owner' => $eligibleOwner,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'isParticipating' => true,
        ]);

        $hospitalRepository = self::getContainer()->get(HospitalRepository::class);
        self::assertCount(2, $hospitalRepository->findParticipatingWithOwner());

        $handler = self::getContainer()->get(SendMonthlySubmissionRemindersMessageHandler::class);
        $handler(new SendMonthlySubmissionRemindersMessage(
            new \DateTimeImmutable('2026-07-01 08:00:00', new \DateTimeZone('Europe/Berlin')),
        ));

        $dispatchRepository = self::getContainer()->get(MonthlyReminderDispatchRepository::class);
        self::assertTrue($dispatchRepository->existsForHospitalPeriodAndTrigger(
            (int) $eligibleHospital->getId(),
            '2026-06',
            MonthlyReminderTrigger::Scheduler->value,
        ));
        self::assertFalse($dispatchRepository->existsForHospitalPeriodAndTrigger(
            (int) $skippedHospital->getId(),
            '2026-06',
            MonthlyReminderTrigger::Scheduler->value,
        ));

        $batchLock = self::getContainer()->get(LockFactory::class)->createLock('monthly-submission-reminder');
        self::assertTrue($batchLock->acquire());
        $batchLock->release();
    }

    /**
     * On the first working day of a month each hospital is reminded by its rhythm (#2101): monthly (chosen or not)
     * every month, quarterly in January, April, July and October, yearly in January. 1 July 2026 and 4 January 2027
     * (1 January a holiday, then the weekend) are first working days.
     *
     * @return iterable<string, array{string, array<string, string|null>}>
     */
    public static function rhythmDispatches(): iterable
    {
        yield '1 July 2026' => ['2026-07-01 08:00:00', ['none' => '2026-06', 'monthly' => '2026-06', 'quarterly' => '2026-Q2', 'yearly' => null]];
        yield '3 August 2026' => ['2026-08-03 08:00:00', ['none' => '2026-07', 'monthly' => '2026-07', 'quarterly' => null, 'yearly' => null]];
        yield '4 January 2027' => ['2027-01-04 08:00:00', ['none' => '2026-12', 'monthly' => '2026-12', 'quarterly' => '2026-Q4', 'yearly' => '2026']];
    }

    /**
     * @param array<string, string|null> $expected rhythm => dispatch period, null for no reminder
     */
    #[DataProvider('rhythmDispatches')]
    public function testEachHospitalIsRemindedByItsRhythm(string $reference, array $expected): void
    {
        self::bootKernel();
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $hospitals = [];
        foreach (['none' => null, 'monthly' => SubmissionRhythm::Monthly, 'quarterly' => SubmissionRhythm::Quarterly, 'yearly' => SubmissionRhythm::Yearly] as $key => $rhythm) {
            $hospitals[$key] = (int) HospitalFactory::createOne([
                'owner' => UserFactory::createOne(['email' => sprintf('rhythm-%s-%s@example.test', $key, bin2hex(random_bytes(4))), 'isVerified' => true]),
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'isParticipating' => true,
                'submissionRhythm' => $rhythm,
            ])->getId();
        }

        self::getContainer()->get(SendMonthlySubmissionRemindersMessageHandler::class)(new SendMonthlySubmissionRemindersMessage(
            new \DateTimeImmutable($reference, new \DateTimeZone('Europe/Berlin')),
        ));

        $periods = [];
        foreach ($hospitals as $key => $hospitalId) {
            $period = self::getContainer()->get(Connection::class)->fetchOne('SELECT reporting_period FROM monthly_reminder_dispatch WHERE hospital_id = ?', [$hospitalId]);
            $periods[$key] = false === $period ? null : (string) $period;
        }
        self::assertSame($expected, $periods);
    }
}
