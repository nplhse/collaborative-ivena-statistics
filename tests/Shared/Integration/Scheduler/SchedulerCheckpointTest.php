<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Scheduler;

use App\Shared\Application\Monitoring\Message\SampleMessengerQueuesMessage;
use App\Shared\Infrastructure\Scheduler\DefaultScheduleProvider;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Scheduler\Generator\MessageGenerator;

/**
 * The checkpoint of the default schedule survives a cache clear and a restart of the worker (#1833). It is in the
 * table scheduler_state, not in var/cache: with `cache.app`, the restarted worker would start from "now" and the
 * missed runs below would be dropped silently.
 *
 * The queue sample runs at minute 5 of every hour (MonitoringScheduleContribution). The worker runs at 10:00 and
 * stops; it is restarted at 11:20. The sample was due at 10:05 and at 11:05 in between. With
 * `processOnlyLastMissedRun(true)` it runs once, for 11:05.
 */
final class SchedulerCheckpointTest extends DatabaseKernelTestCase
{
    public function testTheRestartedWorkerCatchesUpOnTheLastMissedRunAfterACacheClear(): void
    {
        self::bootKernel();
        // The worker's clock is given to the generator; nothing else here reads the time.
        $clock = new MockClock('2026-11-28 10:00:00 UTC');
        self::assertSame([], $this->queueSampleRuns($clock), 'the first run stores the checkpoint and fires nothing');

        // What cache:clear and a new release do to var/cache. Only the app pools: the global clearer would also empty
        // the system pools on disk, which EasyAdmin and others fill only at warmup, and break later tests.
        self::getContainer()->get('cache.app_clearer')->clear('');
        $clock->modify('11:20:00');

        self::assertSame(['2026-11-28 11:05'], $this->queueSampleRuns($clock));
    }

    /** `cache:pool:clear --all` and the global clearer know only the framework pools; the checkpoint is none of them. */
    public function testNoCacheClearerEmptiesTheCheckpoint(): void
    {
        self::bootKernel();

        self::assertFalse(self::getContainer()->get('cache.global_clearer')->hasPool('app.scheduler.state_cache'));
        self::assertTrue(self::getContainer()->get('cache.global_clearer')->hasPool('cache.app'), 'the clearer lists pools by service id');
    }

    /**
     * Runs the default schedule once, as a freshly started worker does, and returns when the queue sample was due.
     *
     * @return list<string>
     */
    private function queueSampleRuns(MockClock $clock): array
    {
        $generator = new MessageGenerator(self::getContainer()->get(DefaultScheduleProvider::class), 'default', $clock);

        $runs = [];
        foreach ($generator->getMessages() as $context => $message) {
            if ($message instanceof SampleMessengerQueuesMessage) {
                $runs[] = $context->triggeredAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i');
            }
        }

        return $runs;
    }
}
