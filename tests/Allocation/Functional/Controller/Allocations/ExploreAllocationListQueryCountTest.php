<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Allocations;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Symfony\Component\HttpFoundation\Request;

/**
 * Baseline without cache: each /explore/allocation request loads ten reference lists from the DB.
 * After cache warmup on the first request, the second request should skip those redundant queries.
 */
final class ExploreAllocationListQueryCountTest extends ListAllocationsControllerTestCase
{
    private const int MIN_SAVED_REFERENCE_QUERIES = 5;

    public function testSecondRequestUsesFewerReferenceQueries(): void
    {
        $client = $this->createClientAsParticipant();
        $this->seedDependencies();

        AllocationFactory::createOne();

        $client->enableProfiler();
        $client->request(Request::METHOD_GET, '/explore/allocation?limit=10');
        self::assertResponseIsSuccessful();
        $firstCount = $this->doctrineQueryCount($client->getProfile());

        $client->enableProfiler();
        $client->request(Request::METHOD_GET, '/explore/allocation?limit=10');
        self::assertResponseIsSuccessful();
        $secondCount = $this->doctrineQueryCount($client->getProfile());

        self::assertGreaterThanOrEqual(
            self::MIN_SAVED_REFERENCE_QUERIES,
            $firstCount - $secondCount,
            sprintf(
                'Expected at least %d fewer DB queries on cached /explore/allocation request (first: %d, second: %d).',
                self::MIN_SAVED_REFERENCE_QUERIES,
                $firstCount,
                $secondCount,
            ),
        );
    }

    private function doctrineQueryCount(?\Symfony\Component\HttpKernel\Profiler\Profile $profile): int
    {
        self::assertNotNull($profile);

        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }
}
