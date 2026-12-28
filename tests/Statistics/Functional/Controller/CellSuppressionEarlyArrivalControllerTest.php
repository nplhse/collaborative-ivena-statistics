<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Tests\Statistics\Support\SeedsCellSuppressionCases;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * The cases of CellSuppressionControllerTest, but the 3 CellFew cases take 5 minutes instead of 20, so they form
 * their own transport time bucket (#1858).
 */
#[Group('materialized-view')]
final class CellSuppressionEarlyArrivalControllerTest extends DashboardControllerTestCase
{
    use ClockSensitiveTrait;
    use SeedsCellSuppressionCases;

    /**
     * Buckets: 3 cases under 10 minutes (CellFew, 3 hospitals) and 19 at 20–30 minutes. The small bucket is hidden,
     * and the other one with it, because together they add up to the known total; their columns and chart bars are hidden.
     */
    public function testTransportTimeProfileHidesTheColumnsOfHiddenBuckets(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        self::seedCellSuppressionCases(fewArrivesEarly: true);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/reports/transport_time_profile?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        $page = (string) preg_replace('/\s+/', ' ', $crawler->filter('body')->text());
        // The bucket counts and the rankings: each hidden column keeps its ranked names, not their figures.
        self::assertStringContainsString('Cases < 10 0 hidden', $page);
        self::assertStringContainsString('CellFew < 10', $page);
        self::assertStringContainsString('CellBig hidden', $page);
        // #3090: no time class has a value to show, so the chart and its data are left out.
        self::assertCount(1, $crawler->filter('[data-testid="stats-ttp-chart-card"] [data-testid="chart-card-all-hidden"]'));
        self::assertCount(0, $crawler->filter('[data-generic-analysis-chart-specs-value]'));
    }
}
