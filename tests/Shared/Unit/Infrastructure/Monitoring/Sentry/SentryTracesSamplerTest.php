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
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;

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

    #[DataProvider('unsampledRoutes')]
    public function testHealthChecksPollingAndPublicPagesAreNeverSampled(string $name, ?bool $parentSampled, float $expected): void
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
    public static function unsampledRoutes(): iterable
    {
        yield 'health check' => ['GET app_health', null, 0.0];
        yield 'health check with a sampled parent' => ['GET app_health', true, 0.0];
        yield 'notification polling' => ['GET app_notification_poll', null, 0.0];
        yield 'notification polling with a sampled parent' => ['GET app_notification_poll', true, 0.0];
        yield 'notification page is sampled' => ['GET app_notification_index', null, 1.0];
        yield 'CMS page' => ['GET app_page_show', null, 0.0];
        yield 'blog post' => ['GET app_blog_show', null, 0.0];
        yield 'blog feed' => ['GET app_blog_rss', null, 0.0];
        yield 'blog comment is sampled' => ['POST app_blog_comment_create', null, 1.0];
        yield 'locale switch' => ['GET app_locale_switch', null, 0.0];
        yield 'robots.txt' => ['GET app_robots_txt', null, 0.0];
        yield 'XML sitemap' => ['GET app_xml_sitemap', null, 0.0];
        yield 'HTML sitemap' => ['GET app_sitemap', null, 0.0];
        yield 'media file, HEAD request' => ['HEAD app_media_file', null, 0.0];
        yield 'Sentry tunnel' => ['POST app_monitoring_tunnel', true, 0.0];
        yield 'CSP report' => ['POST app_monitoring_csp_report', null, 0.0];
        yield 'statistics page is sampled' => ['GET app_stats_dashboard', null, 1.0];
        yield 'unrouted request is sampled' => ['GET https://example.test/app_health', null, 1.0];
        yield 'name without a method is sampled' => ['app_health', null, 1.0];
    }

    public function testRouteNamesOnlyApplyToRequests(): void
    {
        $sampler = new SentryTracesSampler(1.0);

        self::assertSame(1.0, $sampler($this->context('console.command', 'GET app_health')));
    }

    #[DataProvider('startPageVisitors')]
    public function testTheStartPageIsOnlySampledForSignedInUsers(?UserInterface $user, float $expected): void
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $sampler = new SentryTracesSampler(1.0, [], $security);

        $rate = $sampler($this->context('http.server', 'GET app_default'));

        self::assertSame($expected, $rate);
    }

    /**
     * @return iterable<string, array{?UserInterface, float}>
     */
    public static function startPageVisitors(): iterable
    {
        yield 'guest sees the public start page' => [null, 0.0];
        yield 'signed-in user sees the dashboard' => [new InMemoryUser('user', null), 1.0];
    }

    private function context(string $op, string $name = '<unlabeled transaction>'): SamplingContext
    {
        return SamplingContext::getDefault(TransactionContext::make()->setOp($op)->setName($name));
    }
}
