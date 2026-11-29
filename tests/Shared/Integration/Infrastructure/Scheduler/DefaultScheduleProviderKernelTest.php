<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Infrastructure\Scheduler;

use App\Analytics\Application\Message\AggregateDailyAnalyticsMessage;
use App\Content\Application\Message\CheckMediaIntegrityMessage;
use App\Content\Application\Message\CleanUpReactionsMessage;
use App\Encounter\Application\Message\CleanUpEncountersMessage;
use App\Encounter\Application\Message\DeleteExpiredEncounterSourceFilesMessage;
use App\Engagement\Application\Message\SendMonthlySubmissionRemindersMessage;
use App\Feedback\Application\Message\PurgeQuarantinedFeedbackMessage;
use App\Feedback\Application\Message\SendFeedbackQuarantineSummaryMessage;
use App\Import\Application\Message\CheckImportCyclesMessage;
use App\Import\Application\Message\PurgePendingImportUploadsMessage;
use App\Kpi\Application\Message\GenerateDailyKpisMessage;
use App\Notification\Application\Message\CleanUpNotificationsMessage;
use App\Notification\Application\Message\ReconcileNotificationsMessage;
use App\Research\Application\Message\CleanUpDataExportsMessage;
use App\Research\Application\Message\EvaluateDataRequestDeadlinesMessage;
use App\Shared\Application\Monitoring\Message\CleanUpMonitoringMessage;
use App\Shared\Application\Monitoring\Message\SampleMessengerQueuesMessage;
use App\Shared\Infrastructure\Scheduler\DefaultScheduleProvider;
use App\Statistics\Application\Message\CheckOverviewMaterializedViews;
use App\Statistics\Application\Message\RebuildClosureVolumeProjection;
use App\Storage\Application\Message\MeasureStorageMessage;
use App\User\Application\Message\AggregateLoginFailuresMessage;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;
use Symfony\Component\Scheduler\Trigger\StaticMessageProvider;

final class DefaultScheduleProviderKernelTest extends KernelTestCase
{
    public function testContainerWiresEveryScheduleContribution(): void
    {
        self::bootKernel();
        $provider = self::getContainer()->get(DefaultScheduleProvider::class);
        $recurringMessages = $provider->getSchedule()->getRecurringMessages();
        self::assertCount(21, $recurringMessages);

        $classes = [];
        foreach ($recurringMessages as $recurringMessage) {
            self::assertInstanceOf(RecurringMessage::class, $recurringMessage);
            $trigger = $recurringMessage->getTrigger();
            self::assertInstanceOf(CronExpressionTrigger::class, $trigger);
            $messageProvider = $recurringMessage->getProvider();
            self::assertInstanceOf(StaticMessageProvider::class, $messageProvider);
            $messages = iterator_to_array($messageProvider->getMessages(new MessageContext(
                name: 'default',
                id: 'kernel-'.(string) $trigger,
                trigger: $trigger,
                triggeredAt: new \DateTimeImmutable('2026-11-27 10:00:00'),
            )));
            self::assertCount(1, $messages);
            $classes[] = $messages[0]::class;
        }

        self::assertContains(GenerateDailyKpisMessage::class, $classes);
        self::assertContains(SendMonthlySubmissionRemindersMessage::class, $classes);
        self::assertContains(AggregateDailyAnalyticsMessage::class, $classes);
        self::assertContains(RebuildClosureVolumeProjection::class, $classes);
        self::assertContains(CleanUpNotificationsMessage::class, $classes);
        self::assertContains(ReconcileNotificationsMessage::class, $classes);
        self::assertContains(MeasureStorageMessage::class, $classes);
        self::assertContains(EvaluateDataRequestDeadlinesMessage::class, $classes);
        self::assertContains(CleanUpDataExportsMessage::class, $classes);
        self::assertContains(SampleMessengerQueuesMessage::class, $classes);
        self::assertContains(CleanUpMonitoringMessage::class, $classes);
        self::assertContains(DeleteExpiredEncounterSourceFilesMessage::class, $classes);
        self::assertContains(CleanUpEncountersMessage::class, $classes);
        self::assertContains(SendFeedbackQuarantineSummaryMessage::class, $classes);
        self::assertContains(PurgeQuarantinedFeedbackMessage::class, $classes);
        self::assertContains(PurgePendingImportUploadsMessage::class, $classes);
        self::assertContains(CheckImportCyclesMessage::class, $classes);
        self::assertContains(CheckMediaIntegrityMessage::class, $classes);
        self::assertContains(CleanUpReactionsMessage::class, $classes);
        self::assertContains(AggregateLoginFailuresMessage::class, $classes);
        self::assertContains(CheckOverviewMaterializedViews::class, $classes);
    }
}
