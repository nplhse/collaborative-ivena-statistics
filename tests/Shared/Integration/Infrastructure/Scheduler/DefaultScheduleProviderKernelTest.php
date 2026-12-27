<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Infrastructure\Scheduler;

use App\Allocation\Application\Message\DeleteUnusedReferringTermsMessage;
use App\Analytics\Application\Message\AggregateDailyAnalyticsMessage;
use App\Content\Application\Message\CheckMediaIntegrityMessage;
use App\Content\Application\Message\CleanUpReactionsMessage;
use App\Content\Application\Message\RefreshPageStatisticsMessage;
use App\Encounter\Application\Message\CleanUpEncountersMessage;
use App\Encounter\Application\Message\DeleteExpiredEncounterSourceFilesMessage;
use App\Engagement\Application\Message\SendMonthlySubmissionRemindersMessage;
use App\Feedback\Application\Message\PurgeQuarantinedFeedbackMessage;
use App\Feedback\Application\Message\SendFeedbackQuarantineSummaryMessage;
use App\Import\Application\Message\CheckImportCyclesMessage;
use App\Import\Application\Message\DeleteExpiredImportRawDataMessage;
use App\Import\Application\Message\PurgePendingImportUploadsMessage;
use App\Kpi\Application\Message\GenerateDailyKpisMessage;
use App\Notification\Application\Message\CleanUpNotificationsMessage;
use App\Notification\Application\Message\ReconcileNotificationsMessage;
use App\Research\Application\Message\CleanUpDataExportsMessage;
use App\Research\Application\Message\EvaluateDataRequestDeadlinesMessage;
use App\Shared\Application\Audit\Message\EraseExpiredAuditConnectionDataMessage;
use App\Shared\Application\Monitoring\Message\CleanUpMonitoringMessage;
use App\Shared\Application\Monitoring\Message\SampleMessengerQueuesMessage;
use App\Shared\Application\Monitoring\Message\SchedulerHeartbeatMessage;
use App\Shared\Application\Monitoring\Message\WatchHealthMessage;
use App\Shared\Infrastructure\Scheduler\DefaultScheduleProvider;
use App\Statistics\Application\Message\CheckOverviewMaterializedViews;
use App\Statistics\Application\Message\RebuildClosureVolumeProjection;
use App\Statistics\Application\Message\RefreshStatisticsCaches;
use App\Storage\Application\Message\MeasureStorageMessage;
use App\User\Application\Message\AggregateLoginFailuresMessage;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Messenger\RunCommandMessage;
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

        self::assertEqualsCanonicalizing(
            [
                GenerateDailyKpisMessage::class,
                SendMonthlySubmissionRemindersMessage::class,
                AggregateDailyAnalyticsMessage::class,
                RebuildClosureVolumeProjection::class,
                CleanUpNotificationsMessage::class,
                ReconcileNotificationsMessage::class,
                MeasureStorageMessage::class,
                EvaluateDataRequestDeadlinesMessage::class,
                CleanUpDataExportsMessage::class,
                SampleMessengerQueuesMessage::class,
                CleanUpMonitoringMessage::class,
                SchedulerHeartbeatMessage::class,
                WatchHealthMessage::class,
                EraseExpiredAuditConnectionDataMessage::class,
                DeleteExpiredEncounterSourceFilesMessage::class,
                CleanUpEncountersMessage::class,
                SendFeedbackQuarantineSummaryMessage::class,
                PurgeQuarantinedFeedbackMessage::class,
                PurgePendingImportUploadsMessage::class,
                CheckImportCyclesMessage::class,
                DeleteExpiredImportRawDataMessage::class,
                CheckMediaIntegrityMessage::class,
                CleanUpReactionsMessage::class,
                RefreshPageStatisticsMessage::class,
                AggregateLoginFailuresMessage::class,
                DeleteUnusedReferringTermsMessage::class,
                CheckOverviewMaterializedViews::class,
                RunCommandMessage::class,
                RefreshStatisticsCaches::class,
            ],
            $this->messageClasses($recurringMessages),
        );
    }

    /**
     * The class of the one message each recurring message sends.
     *
     * @param array<array-key, mixed> $recurringMessages
     *
     * @return list<class-string>
     */
    private function messageClasses(array $recurringMessages): array
    {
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

        return $classes;
    }
}
