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
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * A cross-hospital result with a single contributing hospital fails the comparison rule (#1857): a participant sees
 * the placeholder state, an administrator the figures.
 */
final class ComparisonRuleControllerTest extends DashboardControllerTestCase
{
    use ClockSensitiveTrait;

    /** @return iterable<string, array{string, string}> */
    public static function pages(): iterable
    {
        yield 'dashboard' => ['/statistics/?scope=public&period=all', '[data-testid="stats-comparison-withheld"]'];
        yield 'self benchmark frame' => ['/statistics/overview/self-benchmark?scope=public&period=all', '[data-testid="stats-overview-self-benchmark-withheld"]'];
        yield 'top reports frame' => ['/statistics/overview/top-reports?scope=public&period=all', '[data-testid="stats-overview-top-reports-withheld"]'];
        yield 'monthly report' => ['/statistics/reports/monthly?scope=public&year=2026&month=3', '[data-testid="stats-comparison-withheld"]'];
        yield 'transport time profile' => ['/statistics/reports/transport_time_profile?scope=public&period=all', '[data-testid="stats-comparison-withheld"]'];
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
            [$crawler->filter($withheldSelector)->count(), $crawler->filter('[data-indication-dashboard-charts-payload-value], [data-analysis-chart-spec-value], [data-generic-analysis-chart-specs-value]')->count()],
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
     * One state with two dispatch areas. The first has three hospitals (a dispatch area scope needs three), but only one
     * of them has cases in March 2026; the other two only in January 2025. The second dispatch area has two hospitals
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
        $hospitals = [[$single, '2026-03'], [$single, '2025-01'], [$single, '2025-01'], [$pair, '2026-03'], [$pair, '2026-03']];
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
