<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Sentry;

use App\Shared\Infrastructure\Monitoring\JobRun\JobRunSentryProfile;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryTracesSampler;
use App\Statistics\ClosureAnalytics\Infrastructure\Monitoring\ClosureRebuildSentryProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sentry\Tracing\SamplingContext;
use Sentry\Tracing\TransactionContext;

final class SentryTracesSamplerTest extends TestCase
{
    /**
     * @param list<JobRunSentryProfile> $profiles
     */
    #[DataProvider('jobRunOps')]
    public function testJobRunOpsAreSampledCompletely(array $profiles, float $expected): void
    {
        $sampler = new SentryTracesSampler(0.2, $profiles);

        $rate = $sampler($this->context('closure.rebuild'));

        self::assertSame($expected, $rate);
    }

    /**
     * @return iterable<string, array{list<JobRunSentryProfile>, float}>
     */
    public static function jobRunOps(): iterable
    {
        yield 'op of a registered profile' => [[new ClosureRebuildSentryProfile()], 1.0];
        yield 'only ops of a registered profile' => [[], 0.2];
    }

    #[DataProvider('otherTransactions')]
    public function testOtherTransactionsKeepTheGlobalRate(float $globalRate, string $op): void
    {
        $sampler = new SentryTracesSampler($globalRate);

        $rate = $sampler($this->context($op));

        self::assertSame($globalRate, $rate);
    }

    /**
     * @return iterable<string, array{float, string}>
     */
    public static function otherTransactions(): iterable
    {
        yield 'console command at 0.2' => [0.2, 'console.command'];
        yield 'http request at 0.0' => [0.0, 'http.server'];
    }

    #[DataProvider('parentDecisions')]
    public function testAParentDecisionWins(bool $parentSampled, float $globalRate, float $expected): void
    {
        $sampler = new SentryTracesSampler($globalRate);
        $context = $this->context('http.server');
        $context->setParentSampled($parentSampled);

        $rate = $sampler($context);

        self::assertSame($expected, $rate);
    }

    /**
     * @return iterable<string, array{bool, float, float}>
     */
    public static function parentDecisions(): iterable
    {
        yield 'sampled parent' => [true, 0.0, 1.0];
        yield 'unsampled parent' => [false, 1.0, 0.0];
    }

    #[DataProvider('pollingTransactions')]
    public function testHealthChecksAndNotificationPollingAreNeverSampled(string $name, ?bool $parentSampled, float $expected): void
    {
        $sampler = new SentryTracesSampler(1.0);
        $context = $this->context('http.server', $name);
        $context->setParentSampled($parentSampled);

        $rate = $sampler($context);

        self::assertSame($expected, $rate);
    }

    /**
     * @return iterable<string, array{string, ?bool, float}>
     */
    public static function pollingTransactions(): iterable
    {
        yield 'health check' => ['GET app_health', null, 0.0];
        yield 'health check with a sampled parent' => ['GET app_health', true, 0.0];
        yield 'notification polling' => ['GET app_notification_poll', null, 0.0];
        yield 'notification polling with a sampled parent' => ['GET app_notification_poll', true, 0.0];
        yield 'notification page is sampled' => ['GET app_notification_index', null, 1.0];
    }

    private function context(string $op, string $name = '<unlabeled transaction>'): SamplingContext
    {
        return SamplingContext::getDefault(TransactionContext::make()->setOp($op)->setName($name));
    }
}
