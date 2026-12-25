<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Command;

use App\Statistics\Application\Message\RefreshStatisticsCaches;
use App\Statistics\Application\Message\WarmBenchmarkingCache;
use App\Statistics\Application\Message\WarmCaseFlowCache;
use App\Statistics\Application\Message\WarmClosureVolumeBurdenCache;
use App\Statistics\Application\Message\WarmPublicViewsCache;
use App\Statistics\Application\MessageHandler\RefreshStatisticsCachesHandler;
use App\Statistics\UI\Console\Command\WarmStatisticsCachesCommand;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * `app:statistics:warm-caches` runs after every deploy, because each release starts with an empty cache (#3205).
 */
final class WarmStatisticsCachesCommandTest extends KernelTestCase
{
    public function testQueuesTheWarmingOnlyWithApply(): void
    {
        $tester = new CommandTester(self::getContainer()->get(WarmStatisticsCachesCommand::class));

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        self::assertQueuedMessageCount(0, 'async_priority_low');

        $tester->execute(['--apply' => true]);
        $tester->assertCommandIsSuccessful();
        self::assertQueuedMessageCount(1, 'async_priority_low', RefreshStatisticsCaches::class);
    }

    public function testTheRefreshQueuesEveryWarmingAndDropsTheClosureResults(): void
    {
        $closureCache = self::getContainer()->get('cache.statistics.closure_volume');
        self::assertInstanceOf(CacheInterface::class, $closureCache);
        $closureCache->get('burden', static fn (): string => 'yesterday');

        self::getContainer()->get(RefreshStatisticsCachesHandler::class)(new RefreshStatisticsCaches());

        self::assertQueuedMessageCount(1, 'async_priority_low', WarmBenchmarkingCache::class);
        self::assertQueuedMessageCount(1, 'async_priority_low', WarmCaseFlowCache::class);
        self::assertQueuedMessageCount(1, 'async_priority_low', WarmPublicViewsCache::class);
        self::assertQueuedMessageCount(1, 'async_priority_low', WarmClosureVolumeBurdenCache::class);
        self::assertSame('today', $closureCache->get('burden', static fn (): string => 'today'));
    }
}
