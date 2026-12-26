<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * A cross-hospital result with a single contributing hospital fails the comparison rule (#1857): a participant sees
 * the placeholder state, an administrator the figures.
 */
#[Group('materialized-view')]
final class ComparisonRuleControllerTest extends DashboardControllerTestCase
{
    use ClockSensitiveTrait;

    /** @return iterable<string, array{string, string}> */
    public static function pages(): iterable
    {
        yield 'dashboard' => ['/statistics/?scope=public&period=all', '[data-testid="stats-comparison-withheld"]'];
        yield 'self benchmark frame' => ['/statistics/overview/self-benchmark?scope=public&period=all', '[data-testid="stats-overview-self-benchmark-withheld"]'];
        yield 'top reports frame' => ['/statistics/overview/top-reports?scope=public&period=all', '[data-testid="stats-overview-top-reports-withheld"]'];
        yield 'capacity frame' => ['/statistics/overview/capacity?scope=public&period=all', '[data-testid="stats-overview-capacity-withheld"]'];
        yield 'monthly report' => ['/statistics/reports/monthly?scope=public&year=2026&month=3', '[data-testid="stats-comparison-withheld"]'];
        yield 'transport time profile' => ['/statistics/reports/transport_time_profile?scope=public&period=all', '[data-testid="stats-comparison-withheld"]'];
        yield 'top list' => ['/statistics/top-lists/top_departments?scope=public&period=all', '[data-testid="stats-top-lists-withheld"]'];
        yield 'top list comparison' => ['/statistics/top-lists/top_departments?scope=public&period=all&compare=1&comparison_scope=public&comparison_period=all', '[data-testid="stats-top-lists-withheld"]'];
        yield 'benchmarking' => ['/statistics/benchmarking?scope=public&period=all&comparison_scope=public&comparison_period=all', '[data-testid="stats-comparison-withheld"]'];
        yield 'closed department assignments' => ['/statistics/closed-department-assignments?scope=public&period=all', '[data-testid="stats-closed-department-withheld"]'];
        yield 'closed department rankings frame' => ['/statistics/closed-department-assignments/rankings?scope=public&period=all', '[data-testid="stats-closed-department-rankings-withheld"]'];
        yield 'closed department details frame' => ['/statistics/closed-department-assignments/details?scope=public&period=all', '[data-testid="stats-closed-department-details-withheld"]'];
        yield 'closed department card frame' => ['/statistics/closed-department-assignments/cards/department?scope=public&period=all', '[data-testid="stats-closed-department-departments-withheld"]'];
    }

    #[DataProvider('pages')]
    public function testParticipantSeesThePlaceholderForASingleHospital(string $url, string $withheldSelector): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        $this->seedSingleHospital();

        $crawler = $client->request(Request::METHOD_GET, $url);

        $this->assertResponseIsSuccessful();
        self::assertSame(
            [1, 0],
            [$crawler->filter($withheldSelector)->count(), $crawler->filter('[data-indication-dashboard-charts-payload-value], [data-analysis-chart-spec-value], [data-generic-analysis-chart-specs-value], [data-benchmarking-charts-payload-value], [data-closed-department-assignments-charts-payload-value], [data-testid="stats-top-lists-export-csv"], [data-testid="stats-top-lists-widget"] table.table-striped')->count()],
        );
    }

    public function testParticipantSeesThePlaceholderOnTheInsightsDashboard(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        $indicationId = $this->seedSingleHospital();

        $crawler = $client->request(Request::METHOD_GET, sprintf('/statistics/insights/indications/%d?scope=public&period=all', $indicationId));

        $this->assertResponseIsSuccessful();
        self::assertSame(
            [1, 0],
            [$crawler->filter('[data-testid="stats-comparison-withheld"]')->count(), $crawler->filter('[data-indication-dashboard-charts-payload-value]')->count()],
        );
        self::assertSelectorNotExists('[data-testid="stats-insights-empty"]');
    }

    public function testParticipantSeesThePlaceholderOnTheInsightsComparison(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        $indicationId = $this->seedSingleHospital();
        $otherIndicationId = (int) IndicationNormalizedFactory::createOne(['name' => 'ComparisonRuleOtherNorm'])->getId();

        $crawler = $client->request(Request::METHOD_GET, sprintf(
            '/statistics/insights/compare?scope=public&period=all&subject_a_dimension=indications&subject_a_id=%d&subject_b_dimension=indications&subject_b_id=%d',
            $indicationId,
            $otherIndicationId,
        ));

        $this->assertResponseIsSuccessful();
        self::assertSame(
            [1, 0],
            [$crawler->filter('[data-testid="stats-comparison-withheld"]')->count(), $crawler->filter('[data-benchmarking-charts-payload-value]')->count()],
        );
    }

    public function testTopListCsvOfAWithheldListCarriesOnlyTheHeaderAndANotice(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        $this->seedSingleHospital();

        $client->request(Request::METHOD_GET, '/statistics/top-lists/top_departments/export.csv?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        $lines = array_values(array_filter(explode("\n", (string) $client->getInternalResponse()->getContent()), static fn (string $line): bool => '' !== trim($line)));
        self::assertCount(2, $lines);
        self::assertStringContainsString('too few hospitals', $lines[1]);
        self::assertStringNotContainsString('ComparisonRuleDept', implode("\n", $lines));
    }

    public function testAdministratorSeesTheFiguresForASingleHospital(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsAdministrator();
        $this->seedSingleHospital();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        self::assertSame(
            [0, 1],
            [$crawler->filter('[data-testid="stats-comparison-withheld"]')->count(), $crawler->filter('[data-indication-dashboard-charts-payload-value]')->count()],
        );
    }

    public function testDashboardOffersTheStateWhenTheDispatchAreaHasOneHospital(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        [$stateId, $dispatchAreaId] = $this->seedStateWithThreeHospitals();

        $crawler = $client->request(Request::METHOD_GET, sprintf('/statistics/?scope=dispatch_area:%d&period=month&year=2026&month=3', $dispatchAreaId));

        $this->assertResponseIsSuccessful();
        // The Overview has the filter drawer since #1041, so the notice also offers it.
        self::assertSame(
            [sprintf('/statistics/?scope=state:%d&period=month&year=2026&month=3', $stateId), 1],
            [
                urldecode((string) $crawler->filter('[data-testid="stats-comparison-withheld-widen"]')->attr('href')),
                $crawler->filter('[data-testid="stats-comparison-withheld-filters-open"]')->count(),
            ],
        );

        $client->request(Request::METHOD_GET, sprintf('/statistics/?scope=state:%d&period=month&year=2026&month=3', $stateId));
        self::assertSelectorNotExists('[data-testid="stats-comparison-withheld"]');
    }

    public function testDispatchAreaDominatedByOneHospitalIsNotOfferedToParticipants(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        $dispatchAreaId = $this->seedDominatedDispatchArea();
        $url = sprintf('/statistics/?scope=dispatch_area:%d&period=all', $dispatchAreaId);

        $client->request(Request::METHOD_GET, $url);

        // 12 of 14 cases of the last 12 months (85.7 %) come from one hospital: above 85 %, so the scope falls back to all hospitals.
        self::assertResponseRedirects();
        self::assertStringContainsString('scope=public', (string) $client->getResponse()->headers->get('Location'));

        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]));
        $client->request(Request::METHOD_GET, $url);
        self::assertResponseIsSuccessful();
    }

    public function testMonthlyReportWidensOnlyTheScopeAndOffersTheFilterDrawer(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        [$stateId, $dispatchAreaId] = $this->seedStateWithThreeHospitals();

        $crawler = $client->request(Request::METHOD_GET, sprintf('/statistics/reports/monthly?scope=dispatch_area:%d&year=2026&month=3', $dispatchAreaId));

        $this->assertResponseIsSuccessful();
        self::assertSame(
            [sprintf('/statistics/reports/monthly?scope=state:%d&year=2026&month=3', $stateId), 1],
            [
                urldecode((string) $crawler->filter('[data-testid="stats-comparison-withheld-widen"]')->attr('href')),
                $crawler->filter('[data-testid="stats-comparison-withheld-filters-open"]')->count(),
            ],
        );
    }

    /**
     * One state with two dispatch areas. The first has three hospitals (a dispatch area scope needs three, and over the
     * last 12 months they pass the comparison rule), but only one of them has cases in March 2026; the other two only in
     * June 2025. The second dispatch area has two hospitals
     * with cases in March 2026. Each hospital has two cases. In March 2026 the first dispatch area fails the rule (one
     * hospital, also for the first quarter), the state passes (three hospitals, largest share 2 / 6).
     *
     * @return array{int, int} state id, id of the dispatch area with one hospital
     */
    private function seedStateWithThreeHospitals(): array
    {
        $user = UserFactory::createOne(['username' => 'comparison-widen-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'ComparisonWidenState']);
        $single = DispatchAreaFactory::createOne(['name' => 'ComparisonWidenSingle', 'state' => $state]);
        $pair = DispatchAreaFactory::createOne(['name' => 'ComparisonWidenPair', 'state' => $state]);
        SpecialityFactory::createOne(['name' => 'ComparisonWidenSpec']);
        DepartmentFactory::createOne(['name' => 'ComparisonWidenDept']);
        AssignmentFactory::createOne(['name' => 'ComparisonWidenAssign']);
        IndicationRawFactory::createOne(['name' => 'ComparisonWidenRaw']);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'ComparisonWidenNorm']);

        $importIds = [];
        $hospitals = [[$single, '2026-03'], [$single, '2025-06'], [$single, '2025-06'], [$pair, '2026-03'], [$pair, '2026-03']];
        foreach ($hospitals as $index => [$dispatchArea, $month]) {
            $hospital = HospitalFactory::createOne([
                'name' => 'ComparisonWidenHospital'.$index,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'tier' => HospitalTier::FULL,
                'location' => HospitalLocation::URBAN,
                // Not the signed-in viewer's hospitals: its own hospitals have no minimum.
                'owner' => $user,
                'createdBy' => $user,
            ]);
            $import = ImportFactory::createOne(['name' => 'ComparisonWidenImport'.$index, 'hospital' => $hospital, 'createdBy' => $user]);
            $importIds[] = (int) $import->getId();

            foreach (['-10 10:00:00', '-20 10:00:00'] as $day) {
                $createdAt = new \DateTimeImmutable($month.$day);
                AllocationFactory::createOne([
                    'import' => $import,
                    'hospital' => $hospital,
                    'state' => $state,
                    'dispatchArea' => $dispatchArea,
                    'indicationNormalized' => $indication,
                    'createdAt' => $createdAt,
                    'arrivalAt' => $createdAt->modify('+20 minutes'),
                ]);
            }
        }

        $this->rebuildProjectionForImports($importIds);
        $this->refreshOverviewMaterializedViews();

        return [(int) $state->getId(), (int) $single->getId()];
    }

    /** @return int dispatch area with three hospitals: 12, 1 and 1 cases in March 2026 */
    private function seedDominatedDispatchArea(): int
    {
        $user = UserFactory::createOne(['username' => 'comparison-dominated-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'ComparisonDominatedState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'ComparisonDominatedDispatch', 'state' => $state]);
        SpecialityFactory::createOne(['name' => 'ComparisonDominatedSpec']);
        DepartmentFactory::createOne(['name' => 'ComparisonDominatedDept']);
        AssignmentFactory::createOne(['name' => 'ComparisonDominatedAssign']);
        IndicationRawFactory::createOne(['name' => 'ComparisonDominatedRaw']);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'ComparisonDominatedNorm']);

        $importIds = [];
        foreach ([12, 1, 1] as $index => $cases) {
            $hospital = HospitalFactory::createOne([
                'name' => 'ComparisonDominatedHospital'.$index,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'tier' => HospitalTier::FULL,
                'location' => HospitalLocation::URBAN,
                // Not the signed-in viewer's hospitals: its own hospitals have no minimum.
                'owner' => $user,
                'createdBy' => $user,
            ]);
            $import = ImportFactory::createOne(['name' => 'ComparisonDominatedImport'.$index, 'hospital' => $hospital, 'createdBy' => $user]);
            $importIds[] = (int) $import->getId();

            for ($day = 1; $day <= $cases; ++$day) {
                $createdAt = new \DateTimeImmutable(sprintf('2026-03-%02d 10:00:00', $day));
                AllocationFactory::createOne([
                    'import' => $import,
                    'hospital' => $hospital,
                    'state' => $state,
                    'dispatchArea' => $dispatchArea,
                    'indicationNormalized' => $indication,
                    'createdAt' => $createdAt,
                    'arrivalAt' => $createdAt->modify('+20 minutes'),
                ]);
            }
        }

        $this->rebuildProjectionForImports($importIds);
        $this->refreshOverviewMaterializedViews();

        return (int) $dispatchArea->getId();
    }

    /** @return int the normalized indication id */
    private function seedSingleHospital(): int
    {
        $user = UserFactory::createOne(['username' => 'comparison-rule-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'ComparisonRuleState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'ComparisonRuleDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'ComparisonRuleHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            // Not the signed-in viewer's hospital: its own hospitals have no minimum.
            'owner' => $user,
            'createdBy' => $user,
        ]);
        SpecialityFactory::createOne(['name' => 'ComparisonRuleSpec']);
        DepartmentFactory::createOne(['name' => 'ComparisonRuleDept']);
        AssignmentFactory::createOne(['name' => 'ComparisonRuleAssign']);
        IndicationRawFactory::createOne(['name' => 'ComparisonRuleRaw']);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'ComparisonRuleNorm']);
        $import = ImportFactory::createOne(['name' => 'ComparisonRuleImport', 'hospital' => $hospital, 'createdBy' => $user]);

        foreach (['2026-03-10 10:00:00', '2026-03-20 10:00:00'] as $createdAt) {
            $createdAt = new \DateTimeImmutable($createdAt);
            AllocationFactory::createOne([
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'indicationNormalized' => $indication,
                'createdAt' => $createdAt,
                'arrivalAt' => $createdAt->modify('+20 minutes'),
            ]);
        }

        $this->rebuildProjectionForImports([(int) $import->getId()]);
        $this->refreshOverviewMaterializedViews();

        return (int) $indication->getId();
    }
}
