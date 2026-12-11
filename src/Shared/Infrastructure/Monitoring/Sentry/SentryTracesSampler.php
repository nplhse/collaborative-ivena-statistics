<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Sentry;

use App\Shared\Infrastructure\Monitoring\JobRun\JobRunSentryProfile;
use Sentry\Tracing\SamplingContext;
use Sentry\Tracing\TransactionContext;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Samples rare, long background jobs completely (the ops of every JobRunSentryProfile),
 * never samples uptime checks, notification polling and public pages, and keeps the global rate for everything else.
 * Once a traces_sampler is set, Sentry ignores traces_sample_rate, so this sampler applies it itself.
 * Only traces are affected: errors on unsampled routes are still reported.
 *
 * @psalm-suppress UnusedClass Registered as sentry.callback.traces_sampler.
 */
final readonly class SentryTracesSampler
{
    /**
     * Routes never traced, whatever the HTTP method and an incoming trace header say (#974): frequent requests
     * without diagnostic value (uptime checks, notification polling, ADR 016) and the public pages, which make up
     * most of the traffic but not of what the platform is for (CMS pages, blog, locale switch, robots, sitemaps,
     * media files). Decided here, before the transaction collects spans.
     *
     * @var list<string>
     */
    private const array UNSAMPLED_ROUTES = [
        'app_health',
        'app_notification_poll',
        'app_page_show',
        'app_blog_index',
        'app_blog_category',
        'app_blog_tag',
        'app_blog_show',
        'app_blog_rss',
        'app_locale_switch',
        'app_robots_txt',
        'app_xml_sitemap',
        'app_sitemap',
        'app_media_file',
        // The Sentry tunnel and CSP report endpoint (#974): tracing them would add a transaction per forwarded event.
        'app_monitoring_tunnel',
        'app_monitoring_csp_report',
    ];

    /** The start page is public for guests and the dashboard for signed-in users; only the dashboard is traced. */
    private const string START_PAGE_ROUTE = 'app_default';

    /** @var list<string> */
    private array $fullySampledOps;

    /**
     * @param iterable<JobRunSentryProfile> $profiles
     */
    public function __construct(
        private float $tracesSampleRate,
        #[AutowireIterator(JobRunSentryProfile::TAG)]
        iterable $profiles = [],
        private ?Security $security = null,
    ) {
        $ops = [];
        foreach ($profiles as $profile) {
            $ops = [...$ops, ...$profile->sampledOps()];
        }
        $this->fullySampledOps = $ops;
    }

    public function __invoke(SamplingContext $context): float
    {
        $transaction = $context->getTransactionContext();
        if ($transaction instanceof TransactionContext && 'http.server' === $transaction->getOp() && $this->isUnsampledRoute($this->routeOf($transaction->getName()))) {
            return 0.0;
        }
        if (\in_array($transaction?->getOp(), $this->fullySampledOps, true)) {
            return 1.0;
        }
        $parentSampled = $context->getParentSampled();
        if (null !== $parentSampled) {
            return $parentSampled ? 1.0 : 0.0;
        }

        return $this->tracesSampleRate;
    }

    /**
     * sentry-symfony names a routed request transaction "<METHOD> <route>"; unrouted requests carry the URL instead.
     */
    private function routeOf(string $transactionName): ?string
    {
        $parts = explode(' ', $transactionName, 2);

        return 2 === \count($parts) ? $parts[1] : null;
    }

    private function isUnsampledRoute(?string $route): bool
    {
        if (null === $route) {
            return false;
        }
        if (self::START_PAGE_ROUTE === $route) {
            // The tracing listener runs after the firewall, so the user is known when the transaction starts.
            return !$this->security?->getUser() instanceof UserInterface;
        }

        return \in_array($route, self::UNSAMPLED_ROUTES, true);
    }
}
