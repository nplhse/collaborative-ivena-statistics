<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use App\Tests\Support\Statistics\RefreshesStatisticsFunctionalDataTrait;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Sync overview path excludes Self-Benchmark (lazy Turbo-Frame).
 * See docs/04-features/statistics/overview-dashboard-performance.md.
 */
#[ResetDatabase]
final class OverviewDashboardQueryCountTest extends WebTestCase
{
    use InteractsWithAuthenticatedUser;
    use RefreshesStatisticsFunctionalDataTrait;

    /**
     * Includes the primary-key lookup of the header notification badge (ADR 016) and, since Symfony 8.1.10
     * collects profiler data after kernel.terminate, the 3 queries of AnalyticsRequestSubscriber::onKernelTerminate()
     * (START TRANSACTION, INSERT analytics_request, COMMIT; the consent is reused from kernel.response). Each cached result (#3205) adds up to two short lookups for its
     * key: the write version of the tables and the first and last row of the period.
     */
    private const int MAX_SYNC_QUERIES = 38;

    public function testOverviewDashboardUsesBoundedQueryCountWithoutSelfBenchmark(): void
    {
        $client = $this->createClientAsRoleUser();
        // Count only the request: the profiler would otherwise include creating the logged-in user.
        $client->getContainer()->get('doctrine.debug_data_holder')->reset();
        $client->enableProfiler();

        $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=month&year=2025&month=6');

        $this->assertResponseIsSuccessful();

        $profile = $client->getProfile();
        self::assertNotNull($profile);

        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $queryCount = $collector->getQueryCount();
        self::assertLessThanOrEqual(
            self::MAX_SYNC_QUERIES,
            $queryCount,
            sprintf('Expected at most %d DB queries on overview sync path, got %d.', self::MAX_SYNC_QUERIES, $queryCount),
        );

        $sqlParts = [];
        foreach ($collector->getQueries() as $connectionQueries) {
            foreach ($connectionQueries as $query) {
                $sqlParts[] = (string) ($query['sql'] ?? '');
            }
        }
        $sqlBlob = strtolower(implode("\n", $sqlParts));
        self::assertStringNotContainsString(' as is_primary', $sqlBlob);
        self::assertStringNotContainsString('as is_comparison', $sqlBlob);
    }
}
