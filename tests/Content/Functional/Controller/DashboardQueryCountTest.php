<?php

declare(strict_types=1);

namespace App\Tests\Content\Functional\Controller;

use App\Tests\Support\Content\RecordedQueries;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The dashboard reads allocation counts from the cache and loads the activity in its own frame.
 */
#[ResetDatabase]
final class DashboardQueryCountTest extends WebTestCase
{
    use Factories;
    use InteractsWithAuthenticatedUser;

    public function testInitialDashboardDoesNotScanAllocationTablesWhenCacheIsWarm(): void
    {
        $client = $this->createClientAsRoleUser();
        $client->request(Request::METHOD_GET, '/');
        $client->enableProfiler();

        $client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        self::assertSame(0, RecordedQueries::count($client, '/allocation_stats_projection|\bfrom\s+"?allocation\b|user_activity/i'));
    }

    public function testActivityEndpointQueriesUserActivity(): void
    {
        $client = $this->createClientAsRoleUser();
        $client->enableProfiler();

        $client->request(Request::METHOD_GET, '/dashboard/activity');

        self::assertResponseIsSuccessful();
        self::assertSame(1, RecordedQueries::count($client, '/user_activity/i'));
        self::assertSame(0, RecordedQueries::count($client, '/allocation_stats_projection/i'));
    }

    public function testActivityTimelineQueriesUserActivityOnce(): void
    {
        $client = $this->createClientAsRoleUser();
        $client->enableProfiler();

        $client->request(Request::METHOD_GET, '/activity');

        self::assertResponseIsSuccessful();
        self::assertSame(1, RecordedQueries::count($client, '/user_activity/i'));
    }
}
