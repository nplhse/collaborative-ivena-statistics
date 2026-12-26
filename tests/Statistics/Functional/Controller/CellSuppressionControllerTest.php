<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Entity\IndicationGroup;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Infrastructure\Factory\IndicationGroupFactory;
use App\Tests\Statistics\Support\SeedsCellSuppressionCases;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * Small cells of a cross-hospital top list (#1858), on the cases of SeedsCellSuppressionCases. They are created
 * once for the class (#2201).
 */
#[Group('materialized-view')]
#[ShareSetUpBeforeClassChanges]
final class CellSuppressionControllerTest extends DashboardControllerTestCase
{
    use ClockSensitiveTrait;
    use CreatesDataForTheClass;
    use SeedsCellSuppressionCases;

    private const string URL = '/statistics/top-lists/top_departments?scope=public&period=all';

    private static int $indicationId = 0;

    private static int $fewIndicationId = 0;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $ids = self::createDataForTheClass(static fn (): array => self::seedCellSuppressionCases());
        self::$indicationId = $ids['indicationId'];
        self::$fewIndicationId = $ids['fewIndicationId'];
    }

    public function testParticipantSeesSmallCellsAsTextWithoutShare(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, self::URL);

        $this->assertResponseIsSuccessful();
        self::assertSame(
            [['CellBig', 'hidden', '—'], ['CellAlone', '< 3 hospitals', '—'], ['CellFew', '< 10', '—']],
            $this->rows($crawler),
        );
        self::assertCount(1, $crawler->filter('[data-testid="stats-cell-suppression-note"]'));
    }

    public function testParticipantCsvCarriesTheSameTexts(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $client->request(Request::METHOD_GET, '/statistics/top-lists/top_departments/export.csv?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        $csv = (string) $client->getInternalResponse()->getContent();
        self::assertStringContainsString('CellAlone,"< 3 hospitals",', $csv);
        self::assertStringContainsString('CellFew,"< 10",', $csv);
    }

    public function testOverviewTopCardHidesTheSameCells(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/overview/top-reports?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        $card = $crawler->filter('[data-testid="stats-overview-top-departments"]');
        self::assertSame(
            [['CellBig', 'hidden', '—'], ['CellAlone', '< 3 hospitals', '—'], ['CellFew', '< 10', '—']],
            $card->filter('tbody tr')->each(static fn (\Symfony\Component\DomCrawler\Crawler $row): array => [
                trim($row->filter('td')->eq(1)->text()),
                trim($row->filter('td')->eq(2)->text()),
                trim($row->filter('td')->eq(3)->text()),
            ]),
        );
        self::assertCount(1, $card->filter('[data-testid="stats-cell-suppression-note"]'));
    }

    public function testOverviewHidesTheCprCellOfOneHospital(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('< 3 hospitals', $crawler->filter('[data-testid="stats-overview-features"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="stats-cell-suppression-note"]'));
        // The sidebar lists both indications (19 + 3 = 22, fewer rows than its limit): the 3 is too small, so the 19
        // is hidden as well.
        self::assertSame(
            [['CellSuppressionNorm', 'hidden'], ['CellSuppressionFewNorm', '< 10']],
            $crawler->filter('[data-testid="stats-executive-indications"] tbody tr')->each(
                static fn (\Symfony\Component\DomCrawler\Crawler $row): array => [trim($row->filter('td')->eq(1)->text()), trim($row->filter('td')->eq(2)->text())],
            ),
        );
    }

    public function testInsightsDashboardHidesTheCprCellOfOneHospital(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, sprintf('/statistics/insights/indications/%d?scope=public&period=all', self::$indicationId));

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('< 3 hospitals', $crawler->filter('[data-testid="stats-indication-clinical"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="stats-cell-suppression-note"]'));
    }

    /**
     * The CellFew indication has 3 cases from 3 hospitals: its case count shows "< 10", so its median age and mean
     * transport time are hidden as well (#2790).
     */
    public function testInsightsDashboardHidesMeansWithAHiddenCaseCount(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, sprintf('/statistics/insights/indications/%d?scope=public&period=all', self::$fewIndicationId));

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('< 10', $crawler->filter('[data-testid="stats-indication-case-count"]')->text());
        self::assertStringNotContainsString('Median age', $crawler->filter('[data-testid="stats-indication-age-groups"]')->text());
        self::assertStringNotContainsString('Mean:', $crawler->filter('[data-testid="stats-indication-transport-time"]')->text());
    }

    /**
     * The 22 cases take 20 minutes, so they share one shown bar. Their ages are spread over bars of fewer than ten
     * cases, so the age card has hidden bars and names no number of values (#2996).
     */
    public function testOverviewNamesTheNumberOfValuesOnlyWithoutAHiddenBar(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        self::assertSame('from 22 values', trim($crawler->filter('[data-testid="stats-overview-transport-time-values"]')->text()));
        self::assertCount(0, $crawler->filter('[data-testid="stats-overview-age-groups-values"]'));
    }

    public function testInsightsDashboardLeavesOutTheNumberOfValuesNextToAHiddenBar(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, sprintf('/statistics/insights/indications/%d?scope=public&period=all', self::$indicationId));

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('from 19 values', $crawler->filter('[data-testid="stats-indication-mean-transport"]')->text());
        $medianAge = $crawler->filter('[data-testid="stats-indication-median-age"]')->text();
        self::assertStringContainsString('Median age', $medianAge);
        self::assertStringNotContainsString('values', $medianAge);
    }

    public function testAdministratorSeesEveryNumberOfValues(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsAdministrator();

        $overview = $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=all');
        $texts = array_map(
            static fn (string $id): string => trim($overview->filter(sprintf('[data-testid="%s"]', $id))->text()),
            ['stats-overview-age-groups-values', 'stats-overview-transport-time-values', 'stats-overview-transport-known-cases'],
        );
        $insight = $client->request(Request::METHOD_GET, sprintf('/statistics/insights/indications/%d?scope=public&period=all', self::$indicationId));

        self::assertSame(['from 22 values', 'from 22 values', 'recorded for 22 cases'], $texts);
        self::assertStringContainsString('from 19 values', $insight->filter('[data-testid="stats-indication-median-age"]')->text());
        self::assertSame('recorded for 19 cases', trim($insight->filter('[data-testid="stats-indication-transport-known-cases"]')->text()));
    }

    public function testBenchmarkingHidesTheCprCellOfOneHospitalOnBothSides(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/benchmarking?scope=public&period=all&comparison_scope=public&comparison_period=all');

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('< 3 hospitals / < 3 hospitals', $crawler->filter('[data-testid="stats-benchmark-clinical-features"]')->text());
    }

    public function testInsightsCompareHidesTheCprCellOfOneSide(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, sprintf(
            '/statistics/insights/compare?scope=public&period=all&subject_a_dimension=indications&subject_a_id=%d&subject_b_dimension=indications&subject_b_id=%d',
            self::$indicationId,
            self::$fewIndicationId,
        ));

        $this->assertResponseIsSuccessful();
        // Side A: the 4 CPR cases of one hospital; side B has no CPR case.
        self::assertStringContainsString('< 3 hospitals / 0.0%', $crawler->filter('[data-testid="stats-insights-compare-clinical"]')->text());
    }

    public function testMonthlyReportHidesSmallDepartmentsAndExplainsThem(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/reports/monthly?scope=public&year=2026&month=3');

        $this->assertResponseIsSuccessful();
        $tops = $crawler->filter('[data-testid="stats-monthly-report-tops"]')->text();
        self::assertStringContainsString('CellAlone < 3 hospitals', (string) preg_replace('/\s+/', ' ', $tops));
        self::assertStringContainsString('CellFew < 10', (string) preg_replace('/\s+/', ' ', $tops));
        self::assertCount(1, $crawler->filter('[data-testid="stats-cell-suppression-note"]'));
    }

    public function testIndicationGroupMemberListHidesTheSmallMember(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        $group = IndicationGroupFactory::createOne(['name' => 'CellSuppressionGroup']);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $groupEntity = $entityManager->find(IndicationGroup::class, $group->getId());
        self::assertNotNull($groupEntity);
        foreach ([self::$indicationId, self::$fewIndicationId] as $memberId) {
            $member = $entityManager->find(IndicationNormalized::class, $memberId);
            self::assertNotNull($member);
            $groupEntity->addIndication($member);
        }
        $entityManager->flush();

        $crawler = $client->request(Request::METHOD_GET, sprintf('/statistics/insights/indication-groups/%d?scope=public&period=all', $group->getId()));

        $this->assertResponseIsSuccessful();
        // 19 + 3 = 22: the 3 is too small, so the 19 is hidden as well.
        $members = (string) preg_replace('/\s+/', ' ', $crawler->filter('[data-testid="stats-indication-group-members"]')->text());
        self::assertStringContainsString('< 10', $members);
        self::assertStringContainsString('hidden', $members);
    }

    public function testTransportTimeProfileHidesSmallDepartmentsOfABucket(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/reports/transport_time_profile?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        // All 22 cases take 20 minutes, so they share one bucket; its department ranking holds CellAlone (one
        // hospital) and CellFew (3 cases).
        $page = (string) preg_replace('/\s+/', ' ', $crawler->filter('body')->text());
        self::assertStringContainsString("CellAlone <\u{a0}3 hosp.", $page);
        self::assertStringContainsString('CellFew < 10', $page);
        self::assertCount(1, $crawler->filter('[data-testid="stats-cell-suppression-note"]'));
    }

    public function testClosedDepartmentRankingHidesTheDepartmentOfOneHospital(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/closed-department-assignments/rankings?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        // Department ranking of the 19 closed cases: CellBig 15 and CellAlone 4 (one hospital).
        $text = (string) preg_replace('/\s+/', ' ', $crawler->filter('body')->text());
        self::assertStringContainsString('CellAlone < 3 hospitals', $text);
        self::assertStringContainsString('CellBig 15', $text);
        self::assertCount(1, $crawler->filter('[data-testid="stats-cell-suppression-note"]'));
    }

    public function testAdministratorSeesTheCprCount(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsAdministrator();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        self::assertStringNotContainsString('< 3 hospitals', $crawler->filter('[data-testid="stats-overview-features"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="stats-cell-suppression-note"]'));
    }

    public function testAdministratorSeesEveryCount(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsAdministrator();

        $crawler = $client->request(Request::METHOD_GET, self::URL);

        $this->assertResponseIsSuccessful();
        self::assertSame(
            [['CellBig', '15', '68.2%'], ['CellAlone', '4', '18.2%'], ['CellFew', '3', '13.6%']],
            $this->rows($crawler),
        );
        self::assertCount(0, $crawler->filter('[data-testid="stats-cell-suppression-note"]'));
    }

    /**
     * @return list<array{string, string, string}>
     */
    private function rows(\Symfony\Component\DomCrawler\Crawler $crawler): array
    {
        return $crawler->filter('[data-testid="stats-top-lists-widget"] table.table-striped tbody tr')->each(
            static fn (\Symfony\Component\DomCrawler\Crawler $row): array => [
                trim($row->filter('td')->eq(1)->text()),
                trim($row->filter('td')->eq(2)->text()),
                trim($row->filter('td')->eq(3)->text()),
            ],
        );
    }
}
