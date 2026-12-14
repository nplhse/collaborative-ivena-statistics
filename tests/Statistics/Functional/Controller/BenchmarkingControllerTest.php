<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class BenchmarkingControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    public function testRedirectsToPublicScopesOnFirstVisitWithoutHospitalAccess(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['username' => 'benchmark-ctrl-'.bin2hex(random_bytes(4))]);
        $client->loginUser($user);

        $client->request(Request::METHOD_GET, '/statistics/benchmarking');

        self::assertResponseRedirects();
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringContainsString('comparison_scope=public', $location);
        self::assertStringContainsString('comparison_period=all', $location);
        self::assertStringContainsString('scope=public', $location);
        self::assertStringContainsString('period=last_12_months', $location);
    }

    public function testRedirectsToMyHospitalsAndHospitalCohortForParticipantOnFirstVisit(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne([
            'username' => 'benchmark-participant-'.bin2hex(random_bytes(4)),
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $state = StateFactory::createOne(['name' => 'BenchmarkDefaultState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'BenchmarkDefaultDispatch', 'state' => $state]);
        HospitalFactory::createOne([
            'name' => 'BenchmarkDefaultHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            'owner' => $user,
        ]);
        $client->loginUser($user);

        $client->request(Request::METHOD_GET, '/statistics/benchmarking');

        self::assertResponseRedirects();
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringContainsString('scope=my_hospitals', $location);
        self::assertStringContainsString('comparison_scope=hospital_cohort', $location);
        self::assertStringContainsString('comparison_period=all', $location);
        self::assertStringContainsString('period=last_12_months', $location);
    }

    public function testRendersBenchmarkingDashboardAfterParticipantDefaultRedirect(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne([
            'username' => 'benchmark-follow-'.bin2hex(random_bytes(4)),
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $state = StateFactory::createOne(['name' => 'BenchmarkFollowState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'BenchmarkFollowDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'BenchmarkFollowHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            'owner' => $user,
        ]);

        SpecialityFactory::createOne(['name' => 'BenchmarkFollowSpec']);
        DepartmentFactory::createOne(['name' => 'BenchmarkFollowDept']);
        AssignmentFactory::createOne(['name' => 'BenchmarkFollowAssign']);
        IndicationRawFactory::createOne(['name' => 'BenchmarkFollowRaw', 'code' => 912_403]);

        $import = ImportFactory::createOne(['name' => 'BenchmarkFollowImport', 'hospital' => $hospital, 'createdBy' => $user]);
        AllocationFactory::createMany(3, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'age' => 70,
            'isWithPhysician' => true,
            'createdAt' => new \DateTimeImmutable('2026-03-01 12:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-01 12:20:00'),
        ]);
        AllocationFactory::createMany(5, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'age' => 45,
            'createdAt' => new \DateTimeImmutable('2024-01-10 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2024-01-10 10:20:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());
        $client->loginUser($user);

        $client->request(Request::METHOD_GET, '/statistics/benchmarking');
        self::assertResponseRedirects();
        $client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="stats-benchmark-heading"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-selection"]');
    }

    /**
     * #1041: 3 emergency and 5 inpatient cases in the last twelve months; "emergency" leaves 3 on both sides.
     */
    public function testTheDrawerFiltersBothSides(): void
    {
        self::mockTime('2026-03-15 12:00:00');
        $client = self::createClient();
        $user = UserFactory::createOne(['username' => 'benchmark-drawer-page-'.bin2hex(random_bytes(4))]);
        $client->loginUser($user);
        $state = StateFactory::createOne(['name' => 'BenchmarkDrawerPageState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'BenchmarkDrawerPageDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne(['name' => 'BenchmarkDrawerPageHospital', 'state' => $state, 'dispatchArea' => $dispatchArea]);
        SpecialityFactory::createOne(['name' => 'BenchmarkDrawerPageSpec']);
        DepartmentFactory::createOne(['name' => 'BenchmarkDrawerPageDept']);
        AssignmentFactory::createOne(['name' => 'BenchmarkDrawerPageAssign']);
        IndicationRawFactory::createOne(['name' => 'BenchmarkDrawerPageRaw', 'code' => 912_422]);
        $import = ImportFactory::createOne(['name' => 'BenchmarkDrawerPageImport', 'hospital' => $hospital, 'createdBy' => $user]);
        $defaults = [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'createdAt' => new \DateTimeImmutable('2026-03-01 12:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-01 12:20:00'),
        ];
        AllocationFactory::createMany(3, [...$defaults, 'urgency' => AllocationUrgency::EMERGENCY]);
        AllocationFactory::createMany(5, [...$defaults, 'urgency' => AllocationUrgency::INPATIENT]);
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $client->request(Request::METHOD_GET, '/statistics/benchmarking', [
            'scope' => 'public',
            'period' => 'last_12_months',
            'comparison_scope' => 'public',
            'comparison_period' => 'all',
            'urgency' => '1',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="statistics-filters-drawer-trigger"]');
        self::assertSelectorExists('[data-testid="statistics-filters-drawer"]');
        self::assertSelectorExists('[data-testid="statistics-filters-active"]');
        self::assertSelectorTextContains('[data-testid="stats-benchmark-primary-cases"]', '3');
        self::assertSelectorTextContains('[data-testid="stats-benchmark-comparison-cases"]', '3');
        self::assertSelectorTextNotContains('[data-testid="stats-benchmark-comparison-cases"]', '8');
    }

    /**
     * #1041 with #1857: hospitals A, B and C with 2 inpatient cases each, A also 1 emergency case. Unfiltered the
     * largest holds 3 of 7 (43 %), so the comparison is shown; "emergency" leaves hospital A alone, so it is withheld.
     */
    public function testTheComparisonRuleIsCheckedOnTheFilteredCases(): void
    {
        self::mockTime('2026-03-15 12:00:00');
        $client = self::createClient();
        $user = UserFactory::createOne(['username' => 'benchmark-drawer-rule-'.bin2hex(random_bytes(4))]);
        $client->loginUser($user);
        $state = StateFactory::createOne(['name' => 'BenchmarkDrawerRuleState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'BenchmarkDrawerRuleDispatch', 'state' => $state]);
        SpecialityFactory::createOne(['name' => 'BenchmarkDrawerRuleSpec']);
        DepartmentFactory::createOne(['name' => 'BenchmarkDrawerRuleDept']);
        AssignmentFactory::createOne(['name' => 'BenchmarkDrawerRuleAssign']);
        IndicationRawFactory::createOne(['name' => 'BenchmarkDrawerRuleRaw', 'code' => 912_423]);
        foreach (['A' => 1, 'B' => 0, 'C' => 0] as $name => $emergency) {
            $hospital = HospitalFactory::createOne([
                'name' => 'BenchmarkDrawerRule'.$name,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'owner' => UserFactory::createOne(),
            ]);
            $import = ImportFactory::createOne(['name' => 'BenchmarkDrawerRuleImport'.$name, 'hospital' => $hospital, 'createdBy' => $user]);
            $defaults = [
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'createdAt' => new \DateTimeImmutable('2026-03-01 12:00:00'),
                'arrivalAt' => new \DateTimeImmutable('2026-03-01 12:20:00'),
            ];
            AllocationFactory::createMany(2, [...$defaults, 'urgency' => AllocationUrgency::INPATIENT]);
            if ($emergency > 0) {
                AllocationFactory::createMany($emergency, [...$defaults, 'urgency' => AllocationUrgency::EMERGENCY]);
            }
            self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());
        }
        $query = [
            'scope' => 'public',
            'period' => 'last_12_months',
            'comparison_scope' => 'public',
            'comparison_period' => 'all',
        ];

        $client->request(Request::METHOD_GET, '/statistics/benchmarking', $query);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="stats-comparison-withheld"]');

        $client->request(Request::METHOD_GET, '/statistics/benchmarking', [...$query, 'urgency' => '1']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="stats-comparison-withheld"]');
    }

    public function testRendersBenchmarkingDashboard(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['username' => 'benchmark-render-'.bin2hex(random_bytes(4))]);
        $client->loginUser($user);

        $state = StateFactory::createOne(['name' => 'BenchmarkRenderState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'BenchmarkRenderDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'BenchmarkRenderHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
        ]);

        SpecialityFactory::createOne(['name' => 'BenchmarkRenderSpec']);
        DepartmentFactory::createOne(['name' => 'BenchmarkRenderDept']);
        AssignmentFactory::createOne(['name' => 'BenchmarkRenderAssign']);
        IndicationRawFactory::createOne(['name' => 'BenchmarkRenderRaw', 'code' => 912_401]);

        $import = ImportFactory::createOne(['name' => 'BenchmarkRenderImport', 'hospital' => $hospital, 'createdBy' => $user]);

        AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'age' => 70,
            'isWithPhysician' => true,
            'createdAt' => new \DateTimeImmutable('2026-03-01 12:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-01 12:20:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $client->request(Request::METHOD_GET, '/statistics/benchmarking', [
            'scope' => 'public',
            'period' => 'last_12_months',
            'comparison_scope' => 'public',
            'comparison_period' => 'all',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="stats-benchmark-heading"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-kpi-tiles"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-indication-mix"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-indication-mix-table"]');
        self::assertSelectorNotExists('[data-testid="stats-benchmark-indication-mix-over-expand"]');
        self::assertSelectorNotExists('[data-testid="stats-benchmark-indication-mix-under-expand"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-selection"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-primary-scope"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-comparison-scope"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-primary-cases"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-comparison-cases"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-selection-edit-button"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-selection-modal"]');
        self::assertSelectorExists('[data-controller="live"]');
        self::assertSelectorExists('[data-live-url-value]');
        self::assertSelectorExists('[data-testid="stats-benchmark-primary-form"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-comparison-form"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-selection-apply"]');
        self::assertGreaterThan(
            0,
            $client->getCrawler()->filter('[data-testid="stats-benchmark-primary-form"] select')->count(),
        );
        self::assertSelectorNotExists('[data-testid="stats-benchmark-kpi-table"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-demographics-age"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-demographics-gender"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-urgency"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-resources"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-clinical-features"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-transport-type"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-transport-times"]');
        self::assertSelectorNotExists('[data-testid="stats-benchmark-transport-mode"]');
        self::assertSelectorNotExists('[data-testid="stats-benchmark-weekdays"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-case-distribution"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-case-distribution"] [data-benchmarking-charts-target="heatmapModeDayTime"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-case-distribution"] [data-benchmarking-charts-target="heatmapModeShift"]');
        self::assertSelectorExists('[data-testid="stats-benchmark-case-distribution-help"]');

        // #2356: the comparison charts offer the PNG download, labelled with both sides.
        foreach (['stats-benchmark-case-distribution', 'stats-benchmark-demographics-age', 'stats-benchmark-transport-times'] as $id) {
            $card = $client->getCrawler()->filter(\sprintf('[data-testid="%s"]', $id));
            self::assertCount(1, $card->filter('[data-testid="chart-card-download"]'), $id);
            self::assertStringContainsString(' vs. ', (string) $card->attr('data-chart-download-context-value'), $id);
        }
    }
}
