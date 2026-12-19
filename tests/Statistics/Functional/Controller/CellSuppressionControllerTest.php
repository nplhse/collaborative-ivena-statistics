<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Entity\IndicationGroup;
use App\Allocation\Domain\Entity\IndicationNormalized;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationGroupFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * Small cells of a cross-hospital top list (#1858). Three foreign hospitals A, B, C in March 2026:
 *   CellBig:   A 5, B 5, C 5 = 15 cases, 3 hospitals → shown
 *   CellFew:   A 1, B 1, C 1 =  3 cases, 3 hospitals → "< 10"
 *   CellAlone: A 4            =  4 cases, 1 hospital  → "< 3 hospitals"
 * The whole result passes the comparison rule (A 10, B 6, C 6 cases). The top list shows every value, so CellAlone
 * and CellFew together are the total minus CellBig: 7 cases, too few, so CellBig is hidden as well (#2517). Only the four CellAlone cases of A are CPR
 * cases, so the CPR cell of the overview and the insights dashboard has one hospital. The CellFew cases have their
 * own indication (3 cases, 3 hospitals); the other 19 cases share one. CellBig and CellAlone (19 cases, A 9, B 5,
 * C 5) are assignments to a closed department.
 */
#[Group('materialized-view')]
final class CellSuppressionControllerTest extends DashboardControllerTestCase
{
    use ClockSensitiveTrait;

    private const string URL = '/statistics/top-lists/top_departments?scope=public&period=all';

    private int $fewIndicationId = 0;

    public function testParticipantSeesSmallCellsAsTextWithoutShare(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        $this->seed();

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
        $this->seed();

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
        $this->seed();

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
        $this->seed();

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
        $indicationId = $this->seed();

        $crawler = $client->request(Request::METHOD_GET, sprintf('/statistics/insights/indications/%d?scope=public&period=all', $indicationId));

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
        $this->seed();

        $crawler = $client->request(Request::METHOD_GET, sprintf('/statistics/insights/indications/%d?scope=public&period=all', $this->fewIndicationId));

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('< 10', $crawler->filter('[data-testid="stats-indication-case-count"]')->text());
        self::assertStringNotContainsString('Median age', $crawler->filter('[data-testid="stats-indication-age-groups"]')->text());
        self::assertStringNotContainsString('Mean:', $crawler->filter('[data-testid="stats-indication-transport-time"]')->text());
    }

    public function testBenchmarkingHidesTheCprCellOfOneHospitalOnBothSides(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/benchmarking?scope=public&period=all&comparison_scope=public&comparison_period=all');

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('< 3 hospitals / < 3 hospitals', $crawler->filter('[data-testid="stats-benchmark-clinical-features"]')->text());
    }

    public function testInsightsCompareHidesTheCprCellOfOneSide(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        $indicationId = $this->seed();
        $fewIndicationId = $this->fewIndicationId;

        $crawler = $client->request(Request::METHOD_GET, sprintf(
            '/statistics/insights/compare?scope=public&period=all&subject_a_dimension=indications&subject_a_id=%d&subject_b_dimension=indications&subject_b_id=%d',
            $indicationId,
            $fewIndicationId,
        ));

        $this->assertResponseIsSuccessful();
        // Side A: the 4 CPR cases of one hospital; side B has no CPR case.
        self::assertStringContainsString('< 3 hospitals / 0.0%', $crawler->filter('[data-testid="stats-insights-compare-clinical"]')->text());
    }

    public function testMonthlyReportHidesSmallDepartmentsAndExplainsThem(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        $this->seed();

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
        $indicationId = $this->seed();
        $group = IndicationGroupFactory::createOne(['name' => 'CellSuppressionGroup']);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $groupEntity = $entityManager->find(IndicationGroup::class, $group->getId());
        self::assertNotNull($groupEntity);
        foreach ([$indicationId, $this->fewIndicationId] as $memberId) {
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
        $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/reports/transport_time_profile?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        // All 22 cases take 20 minutes, so they share one bucket; its department ranking holds CellAlone (one
        // hospital) and CellFew (3 cases).
        $page = (string) preg_replace('/\s+/', ' ', $crawler->filter('body')->text());
        self::assertStringContainsString('CellAlone < 3 hospitals', $page);
        self::assertStringContainsString('CellFew < 10', $page);
        self::assertCount(1, $crawler->filter('[data-testid="stats-cell-suppression-note"]'));
    }

    public function testClosedDepartmentRankingHidesTheDepartmentOfOneHospital(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/closed-department-assignments/rankings?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        // Department ranking of the 19 closed cases: CellBig 15 and CellAlone 4 (one hospital).
        $text = (string) preg_replace('/\s+/', ' ', $crawler->filter('body')->text());
        self::assertStringContainsString('CellAlone < 3 hospitals', $text);
        self::assertStringContainsString('CellBig 15', $text);
        self::assertCount(1, $crawler->filter('[data-testid="stats-cell-suppression-note"]'));
    }

    /**
     * Buckets: 3 cases under 10 minutes (CellFew, 3 hospitals) and 19 at 20–30 minutes. The small bucket is hidden,
     * and the other one with it, because together they add up to the known total; their columns and chart bars are hidden.
     */
    public function testTransportTimeProfileHidesTheColumnsOfHiddenBuckets(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        $this->seed(fewArrivesEarly: true);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/reports/transport_time_profile?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        $page = (string) preg_replace('/\s+/', ' ', $crawler->filter('body')->text());
        // The bucket counts and the rankings: each hidden column keeps its ranked names, not their figures.
        self::assertStringContainsString('Cases < 10 0 hidden', $page);
        self::assertStringContainsString('CellFew < 10', $page);
        self::assertStringContainsString('CellBig hidden', $page);
        $specs = (string) $crawler->filter('[data-generic-analysis-chart-specs-value]')->attr('data-generic-analysis-chart-specs-value');
        self::assertStringContainsString('"suppressedLabels"', $specs);
    }

    public function testAdministratorSeesTheCprCount(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsAdministrator();
        $this->seed();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        self::assertStringNotContainsString('< 3 hospitals', $crawler->filter('[data-testid="stats-overview-features"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="stats-cell-suppression-note"]'));
    }

    public function testAdministratorSeesEveryCount(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsAdministrator();
        $this->seed();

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

    /**
     * @param bool $fewArrivesEarly the 3 CellFew cases take 5 minutes instead of 20, so they form their own bucket
     *
     * @return int the normalized indication id
     */
    private function seed(bool $fewArrivesEarly = false): int
    {
        $user = UserFactory::createOne(['username' => 'cell-suppression-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'CellSuppressionState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'CellSuppressionDispatch', 'state' => $state]);
        SpecialityFactory::createOne(['name' => 'CellSuppressionSpec']);
        AssignmentFactory::createOne(['name' => 'CellSuppressionAssign']);
        IndicationRawFactory::createOne(['name' => 'CellSuppressionRaw']);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'CellSuppressionNorm']);
        $fewIndication = IndicationNormalizedFactory::createOne(['name' => 'CellSuppressionFewNorm']);
        $this->fewIndicationId = (int) $fewIndication->getId();
        $big = DepartmentFactory::createOne(['name' => 'CellBig']);
        $few = DepartmentFactory::createOne(['name' => 'CellFew']);
        $alone = DepartmentFactory::createOne(['name' => 'CellAlone']);

        $cases = [
            'A' => [[$big, 5], [$few, 1], [$alone, 4]],
            'B' => [[$big, 5], [$few, 1]],
            'C' => [[$big, 5], [$few, 1]],
        ];

        $importIds = [];
        foreach ($cases as $name => $departments) {
            $hospital = HospitalFactory::createOne([
                'name' => 'CellSuppressionHospital'.$name,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'tier' => HospitalTier::FULL,
                'location' => HospitalLocation::URBAN,
                // Not the signed-in viewer's hospitals.
                'owner' => $user,
                'createdBy' => $user,
            ]);
            $import = ImportFactory::createOne(['name' => 'CellSuppressionImport'.$name, 'hospital' => $hospital, 'createdBy' => $user]);
            $importIds[] = (int) $import->getId();

            $day = 1;
            foreach ($departments as [$department, $count]) {
                for ($i = 0; $i < $count; ++$i, ++$day) {
                    $createdAt = new \DateTimeImmutable(sprintf('2026-03-%02d 10:00:00', $day));
                    AllocationFactory::createOne([
                        'import' => $import,
                        'hospital' => $hospital,
                        'state' => $state,
                        'dispatchArea' => $dispatchArea,
                        'department' => $department,
                        'isCPR' => $department === $alone,
                        'departmentWasClosed' => $department !== $few,
                        'indicationNormalized' => $department === $few ? $fewIndication : $indication,
                        'createdAt' => $createdAt,
                        'arrivalAt' => $createdAt->modify($fewArrivesEarly && $department === $few ? '+5 minutes' : '+20 minutes'),
                    ]);
                }
            }
        }

        $this->rebuildProjectionForImports($importIds);
        $this->refreshOverviewMaterializedViews();

        return (int) $indication->getId();
    }
}
