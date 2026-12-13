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
use App\Allocation\Infrastructure\Geo\HospitalIsochroneFileStore;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Tests\Support\Geo\DispatchAreaShapes;
use App\Tests\Support\MaterializedView\RefreshesStatisticsMaterializedViewsTrait;
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use App\Tests\Support\Statistics\RefreshesStatisticsFunctionalDataTrait;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
#[Group('materialized-view')]
final class CaseFlowControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use DispatchAreaShapes;
    use Factories;
    use InteractsWithAuthenticatedUser;
    use RefreshesStatisticsFunctionalDataTrait;
    use RefreshesStatisticsMaterializedViewsTrait;

    /**
     * The only hospital with cases is the viewer's own, so the public scope passes the comparison rule (#2529).
     */
    public function testCaseFlowPageShowsAggregatedKpisWithSeededData(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $client = self::createClient();

        $user = UserFactory::createOne(['username' => 'case-flow-ctrl-'.bin2hex(random_bytes(4)), 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $state = StateFactory::createOne(['name' => 'CaseFlowCtrlState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'CaseFlowCtrlDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'CaseFlowCtrlHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            'owner' => $user,
        ]);

        SpecialityFactory::createOne(['name' => 'CaseFlowCtrlSpec']);
        DepartmentFactory::createOne(['name' => 'CaseFlowCtrlDept']);
        AssignmentFactory::createOne(['name' => 'CaseFlowCtrlAssign']);
        IndicationRawFactory::createOne(['name' => 'CaseFlowCtrlRaw', 'code' => 912_502]);

        $import = ImportFactory::createOne(['name' => 'CaseFlowCtrlImport', 'hospital' => $hospital, 'createdBy' => $user]);
        AllocationFactory::createMany(15, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:17:18'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $this->giveDispatchAreasShapes();
        $client->loginUser($user);
        $crawler = $client->request(Request::METHOD_GET, '/statistics/case-flow?scope=public&period=last_12_months');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="stats-case-flow-kpis"]', '15');
        $this->assertSelectorTextContains('[data-testid="stats-case-flow-kpis"]', '100%');
        $this->assertSelectorTextContains('[data-testid="stats-case-flow-kpis"]', '17.3');

        $payloadJson = (string) $crawler->filter('[data-controller="case-flow-charts"]')->attr('data-case-flow-charts-payload-value');
        $payload = json_decode(html_entity_decode($payloadJson, ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('Cases', $crawler->filter('[data-controller="case-flow-charts"]')->attr('data-case-flow-charts-cases-label-value'));
        self::assertSame('system_flow', $payload['mode']);
        // The charts get only what they read; the map data is in the map's own attribute, once (#2334).
        self::assertSame(['mode', 'originBar', 'transportTime'], array_keys($payload));
        $map = $this->mapPayload($crawler);
        self::assertNotEmpty($map['mapFeatures']);
        self::assertSame((string) $dispatchArea->getId(), $map['mapFeatures'][0]['geoKey']);
        $this->assertHasMapFeature($map['mapFeatures'][0]['geoKey']);
        self::assertContains('originChoropleth', $map['layers']);
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-optgroup-origin"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-transport"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-stacked-bar"]');
    }

    /**
     * #1772: the origin bar groups origins below 10 cases as "Other"; in German it reads "Sonstige". The viewer owns
     * the only hospital, so the public scope passes the comparison rule (#2529).
     */
    public function testOriginBarLabelsTheOtherBucketInTheUsersLanguage(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $client = self::createClient();

        $state = StateFactory::createOne(['name' => 'CaseFlowOtherState']);
        $largeOrigin = DispatchAreaFactory::createOne(['name' => 'CaseFlowOtherLarge', 'state' => $state]);
        $smallOrigin = DispatchAreaFactory::createOne(['name' => 'CaseFlowOtherSmall', 'state' => $state]);
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'locale' => 'de']);
        $hospital = HospitalFactory::createOne(['name' => 'CaseFlowOtherHospital', 'state' => $state, 'dispatchArea' => $largeOrigin, 'owner' => $user]);
        SpecialityFactory::createOne(['name' => 'CaseFlowOtherSpec']);
        DepartmentFactory::createOne(['name' => 'CaseFlowOtherDept']);
        AssignmentFactory::createOne(['name' => 'CaseFlowOtherAssign']);
        IndicationRawFactory::createOne(['name' => 'CaseFlowOtherRaw', 'code' => 912_503]);
        $import = ImportFactory::createOne(['name' => 'CaseFlowOtherImport', 'hospital' => $hospital, 'createdBy' => $user]);

        foreach ([[$largeOrigin, 12], [$smallOrigin, 3]] as [$origin, $count]) {
            AllocationFactory::createMany($count, [
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $origin,
                'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
                'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:20:00'),
            ]);
        }

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $client->loginUser($user);
        $crawler = $client->request(Request::METHOD_GET, '/statistics/case-flow?scope=public&period=last_12_months');

        $this->assertResponseIsSuccessful();
        $payloadJson = (string) $crawler->filter('[data-controller="case-flow-charts"]')->attr('data-case-flow-charts-payload-value');
        $payload = json_decode(html_entity_decode($payloadJson, ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(['CaseFlowOtherLarge', 'Sonstige'], $payload['originBar']['labels']);
        self::assertSame([12, 3], $payload['originBar']['values']);
    }

    public function testCaseFlowPageIsDisplayedForPublicScope(): void
    {
        $client = $this->createClientAsRoleUser();
        $client->request(Request::METHOD_GET, '/statistics/case-flow?scope=public&period=last_12_months');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-case-flow-heading-title"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-mode-label"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-kpis"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-map"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-profile"]');
        $this->assertSelectorNotExists('[data-testid="stats-geo-map-segment-dock"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-transport"]');
        $this->assertSelectorExists('[data-testid="stats-geo-map-expand"]');
        $this->assertSelectorExists('[data-testid="stats-geo-map-share-legend"]');
        $this->assertSelectorNotExists('[data-testid="stats-geo-map-layer-origin"]');
        $this->assertSelectorNotExists('[data-testid="stats-geo-map-layer-isochrones"]');
        $this->assertSelectorExists('details summary');
        $this->assertSelectorExists('[data-testid="statistics-filter-department"]');
    }

    public function testStackedBarIsHiddenForPublicScope(): void
    {
        $client = $this->createClientAsRoleUser();
        $client->request(Request::METHOD_GET, '/statistics/case-flow?scope=public&period=last_12_months');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-stacked-bar"]');
    }

    public function testStackedBarIsHiddenForHospitalCohortScope(): void
    {
        $client = $this->createClientAsRoleUser();
        $this->seedEligibleUrbanBasicCohort($client);
        $crawler = $client->request(
            Request::METHOD_GET,
            '/statistics/case-flow?scope=hospital_cohort:urban_basic&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-stacked-bar"]');

        $payloadJson = (string) $crawler->filter('[data-controller="case-flow-charts"]')->attr('data-case-flow-charts-payload-value');
        $payload = json_decode(html_entity_decode($payloadJson, ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('system_flow', $payload['mode']);
        self::assertArrayNotHasKey('flowStackedBar', $payload);
    }

    public function testCaseFlowPageDoesNotExposeForeignHospitalNames(): void
    {
        $client = $this->createClientAsRoleUser();
        $client->request(Request::METHOD_GET, '/statistics/case-flow?scope=public&period=last_12_months');

        $this->assertResponseIsSuccessful();
        $content = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('data-hospital-name', $content);
    }

    public function testRoleUserSeesPublicStateDispatchScopesOnly(): void
    {
        $client = $this->createClientAsRoleUser();
        $crawler = $client->request(
            Request::METHOD_GET,
            '/statistics/case-flow?scope=public&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $labels = $this->scopePrimaryMenuLabels($crawler);
        self::assertContains('All assignments', $labels);
        self::assertNotContains('My hospitals', $labels);
        self::assertNotContains('Hospitals', $labels);
    }

    public function testParticipantWithOwnedHospitalsSeesMyHospitalsLabel(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        HospitalFactory::createOne(['owner' => $user]);
        HospitalFactory::createOne(['owner' => $user]);
        $client->loginUser($user);

        $crawler = $client->request(
            Request::METHOD_GET,
            '/statistics/case-flow?scope=my_hospitals&period=last_12_months',
        );

        $this->assertResponseIsSuccessful();
        $labels = $this->scopePrimaryMenuLabels($crawler);
        self::assertContains('My hospitals', $labels);
        self::assertSelectorExists('[data-testid="stats-case-flow-origin-bar"] [data-testid="chart-card-download"]');
        self::assertSelectorNotExists('[data-testid="stats-case-flow-stacked-bar"]');
    }

    public function testInvalidMyHospitalsScopeRedirectsToPublic(): void
    {
        $client = $this->createClientAsRoleUser();
        $client->followRedirects(false);
        $client->request(
            Request::METHOD_GET,
            '/statistics/case-flow?scope=my_hospitals&period=last_12_months',
        );

        $this->assertResponseStatusCodeSame(302);
        $location = (string) $client->getResponse()->headers->get('Location');
        self::assertStringContainsString('scope=public', $location);
        self::assertStringNotContainsString('my_hospitals', $location);
    }

    public function testHospitalScopeShowsInflowDiagramWithoutOutflowStage(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $client = self::createClient();
        $user = UserFactory::new()->asAdmin()->create();
        $client->loginUser($user);

        $state = StateFactory::createOne(['name' => 'CaseFlowHospitalState']);
        $homeArea = DispatchAreaFactory::createOne(['name' => 'CaseFlowHospitalHome', 'state' => $state]);
        $otherArea = DispatchAreaFactory::createOne(['name' => 'CaseFlowHospitalOther', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'CaseFlowHospitalKlinik',
            'state' => $state,
            'dispatchArea' => $homeArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            'owner' => $user,
            'createdBy' => $user,
        ]);

        SpecialityFactory::createOne(['name' => 'CaseFlowHospitalSpec']);
        DepartmentFactory::createOne(['name' => 'CaseFlowHospitalDept']);
        AssignmentFactory::createOne(['name' => 'CaseFlowHospitalAssign']);
        IndicationRawFactory::createOne(['name' => 'CaseFlowHospitalRaw', 'code' => 912_503]);

        $import = ImportFactory::createOne(['name' => 'CaseFlowHospitalImport', 'hospital' => $hospital, 'createdBy' => $user]);
        AllocationFactory::createMany(7, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $homeArea,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:20:00'),
        ]);
        AllocationFactory::createMany(3, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $otherArea,
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'createdAt' => new \DateTimeImmutable('2026-04-02 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-02 10:25:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $client->request(Request::METHOD_GET, '/statistics/case-flow', [
            'scope' => 'hospital',
            'hospital' => (string) $hospital->getId(),
            'period' => 'last_12_months',
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-mode-label"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-dispatch-flow"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-dispatch-flow-outflow"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-urgency-structure"]');
        $this->assertSelectorTextSame('[data-testid="stats-case-flow-flow-inflow-count"]', '3');
        $this->assertSelectorTextSame('[data-testid="stats-case-flow-flow-local-count"]', '7');
        $this->assertSelectorTextSame('[data-testid="stats-case-flow-flow-total-count"]', '10');
        $this->assertSelectorNotExists('[data-testid="stats-geo-map-layer-origin"]');
        $this->assertSelectorNotExists('[data-testid="stats-geo-map-layer-isochrones"]');
    }

    public function testDispatchAreaScopeShowsInflowAndOutflowDiagram(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $client = self::createClient();
        $user = UserFactory::new()->asAdmin()->create();
        $client->loginUser($user);

        $state = StateFactory::createOne(['name' => 'CaseFlowDaState']);
        $areaA = DispatchAreaFactory::createOne(['name' => 'CaseFlowDaHome', 'state' => $state]);
        $areaB = DispatchAreaFactory::createOne(['name' => 'CaseFlowDaOther', 'state' => $state]);
        $hospitalA = HospitalFactory::createOne([
            'name' => 'CaseFlowDaKlinikA',
            'state' => $state,
            'dispatchArea' => $areaA,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            'owner' => $user,
            'createdBy' => $user,
            'latitude' => 51.31,
            'longitude' => 9.49,
        ]);
        $hospitalB = HospitalFactory::createOne([
            'name' => 'CaseFlowDaKlinikB',
            'state' => $state,
            'dispatchArea' => $areaB,
            'tier' => HospitalTier::BASIC,
            'location' => HospitalLocation::RURAL,
            'owner' => $user,
            'createdBy' => $user,
            'latitude' => 50.80,
            'longitude' => 8.77,
        ]);
        // Third hospital with cases from area A: dispatch area scopes need ScopePrivacyPolicy::MIN_HOSPITALS (3).
        $hospitalC = HospitalFactory::createOne([
            'name' => 'CaseFlowDaKlinikC',
            'state' => $state,
            'dispatchArea' => $areaA,
            'tier' => HospitalTier::BASIC,
            'location' => HospitalLocation::URBAN,
            'owner' => $user,
            'createdBy' => $user,
            'latitude' => 51.20,
            'longitude' => 9.40,
        ]);

        SpecialityFactory::createOne(['name' => 'CaseFlowDaSpec']);
        DepartmentFactory::createOne(['name' => 'CaseFlowDaDept']);
        AssignmentFactory::createOne(['name' => 'CaseFlowDaAssign']);
        IndicationRawFactory::createOne(['name' => 'CaseFlowDaRaw', 'code' => 912_604]);

        $importA = ImportFactory::createOne(['name' => 'CaseFlowDaImportA', 'hospital' => $hospitalA, 'createdBy' => $user]);
        $importB = ImportFactory::createOne(['name' => 'CaseFlowDaImportB', 'hospital' => $hospitalB, 'createdBy' => $user]);
        $importC = ImportFactory::createOne(['name' => 'CaseFlowDaImportC', 'hospital' => $hospitalC, 'createdBy' => $user]);

        AllocationFactory::createMany(7, [
            'import' => $importA,
            'hospital' => $hospitalA,
            'state' => $state,
            'dispatchArea' => $areaA,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:20:00'),
        ]);
        AllocationFactory::createMany(3, [
            'import' => $importA,
            'hospital' => $hospitalA,
            'state' => $state,
            'dispatchArea' => $areaB,
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'createdAt' => new \DateTimeImmutable('2026-04-02 10:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-02 10:25:00'),
        ]);
        AllocationFactory::createMany(4, [
            'import' => $importB,
            'hospital' => $hospitalB,
            'state' => $state,
            'dispatchArea' => $areaA,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2026-04-03 11:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-03 11:22:00'),
        ]);

        AllocationFactory::createMany(2, [
            'import' => $importC,
            'hospital' => $hospitalC,
            'state' => $state,
            'dispatchArea' => $areaA,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2026-04-04 12:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-04 12:15:00'),
        ]);

        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);
        $rebuilder->rebuildForImport($importA->getId());
        $rebuilder->rebuildForImport($importB->getId());
        $rebuilder->rebuildForImport($importC->getId());
        $this->refreshStatisticsMaterializedViews();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/case-flow', [
            'scope' => 'dispatch_area:'.$areaA->getId(),
            'period' => 'last_12_months',
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-mode-label"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-dispatch-flow"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-dispatch-flow-outflow"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-urgency-structure"]');
        $this->assertSelectorTextSame('[data-testid="stats-case-flow-flow-inflow-count"]', '3');
        // Origin area A: 7 to Klinik A, 4 to Klinik B, 2 to Klinik C = 13; plus 3 from area B to Klinik A = 16.
        $this->assertSelectorTextSame('[data-testid="stats-case-flow-flow-local-count"]', '13');
        $this->assertSelectorTextSame('[data-testid="stats-case-flow-flow-total-count"]', '16');

        $map = $this->mapPayload($crawler);

        self::assertSame($areaA->getId(), $map['selectedDispatchAreaId']);
        self::assertContains('destinationHospitals', $map['compactLayers']);
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-stacked-bar"]');
    }

    /**
     * #2516: area A sends 10 cases to each of five hospitals, so the scope is offered, but only A1 and A2 are located
     * in A. The catchment (map, segment profile) would describe two hospitals: page and frame are withheld.
     */
    public function testDispatchAreaScopeIsWithheldWhenItsCatchmentHasTooFewHospitals(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $client = self::createClient();
        $areaId = $this->seedDispatchAreaWithTwoOwnHospitals();
        $this->loginAsRoleUser($client);

        $query = ['scope' => 'dispatch_area:'.$areaId, 'period' => 'last_12_months'];
        $client->request(Request::METHOD_GET, '/statistics/case-flow', $query);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-comparison-withheld"]');
        $this->assertSelectorNotExists('[data-controller="case-flow-charts"]');
        $this->assertSelectorNotExists('[data-geo-map-payload-value]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-profile-frame"]');
        self::assertStringNotContainsString('CaseFlowWithheldA1', (string) $client->getResponse()->getContent());

        $client->request(Request::METHOD_GET, '/statistics/case-flow/segment-profile', $query);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-profile-frame-withheld"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-overview"]');
    }

    public function testDispatchAreaScopeIsShownToAdministratorsDespiteASmallCatchment(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $client = self::createClient();
        $areaId = $this->seedDispatchAreaWithTwoOwnHospitals();
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        $client->request(Request::METHOD_GET, '/statistics/case-flow', ['scope' => 'dispatch_area:'.$areaId, 'period' => 'last_12_months']);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-comparison-withheld"]');
        $this->assertSelectorExists('[data-geo-map-payload-value]');
    }

    /**
     * #2529: three hospitals with 10 male cases each and a fourth with 10 female cases. The public scope passes, but
     * the drawer filter "female" leaves the fourth hospital alone: page and segment-profile frame are withheld.
     */
    public function testPublicScopeIsWithheldWhenTheDrawerFilterLeavesOneHospital(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $client = self::createClient();
        $creator = UserFactory::createOne(['username' => 'case-flow-drawer-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'CaseFlowDrawerState']);
        $area = DispatchAreaFactory::createOne(['name' => 'CaseFlowDrawerArea', 'state' => $state]);
        SpecialityFactory::createOne(['name' => 'CaseFlowDrawerSpec']);
        DepartmentFactory::createOne(['name' => 'CaseFlowDrawerDept']);
        AssignmentFactory::createOne(['name' => 'CaseFlowDrawerAssign']);
        IndicationRawFactory::createOne(['name' => 'CaseFlowDrawerRaw', 'code' => 925_164]);

        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);
        $hospitals = [
            'CaseFlowDrawerM1' => AllocationGender::MALE,
            'CaseFlowDrawerM2' => AllocationGender::MALE,
            'CaseFlowDrawerM3' => AllocationGender::MALE,
            'CaseFlowDrawerF1' => AllocationGender::FEMALE,
        ];
        foreach ($hospitals as $name => $gender) {
            $hospital = HospitalFactory::createOne(['name' => $name, 'state' => $state, 'dispatchArea' => $area, 'owner' => $creator]);
            $import = ImportFactory::createOne(['name' => $name.'Import', 'hospital' => $hospital, 'createdBy' => $creator]);
            AllocationFactory::createMany(10, [
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $area,
                'gender' => $gender,
                'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
                'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:20:00'),
            ]);
            $rebuilder->rebuildForImport($import->getId());
        }
        $this->refreshStatisticsMaterializedViews();
        $this->loginAsRoleUser($client);

        $client->request(Request::METHOD_GET, '/statistics/case-flow', ['scope' => 'public', 'period' => 'last_12_months']);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-comparison-withheld"]');
        $this->assertSelectorExists('[data-geo-map-payload-value]');

        $query = ['scope' => 'public', 'period' => 'last_12_months', 'gender' => '2'];
        $client->request(Request::METHOD_GET, '/statistics/case-flow', $query);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-comparison-withheld"]');
        $this->assertSelectorNotExists('[data-controller="case-flow-charts"]');
        $this->assertSelectorNotExists('[data-geo-map-payload-value]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-profile-frame"]');

        $client->request(Request::METHOD_GET, '/statistics/case-flow/segment-profile', $query);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-profile-frame-withheld"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-overview"]');
    }

    /**
     * #2516: three destination hospitals with 10 cases each and one other with 3 (33 in total); the viewer owns the
     * first one. Only its pin carries count and share; the others keep name and location, the small one included,
     * and so does a participating hospital without any case.
     */
    public function testDestinationPinsShowFiguresOnlyForOwnHospitals(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $client = self::createClient();
        $viewer = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        $other = UserFactory::createOne(['username' => 'case-flow-pins-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'CaseFlowPinsState']);
        $area = DispatchAreaFactory::createOne(['name' => 'CaseFlowPinsArea', 'state' => $state]);
        SpecialityFactory::createOne(['name' => 'CaseFlowPinsSpec']);
        DepartmentFactory::createOne(['name' => 'CaseFlowPinsDept']);
        AssignmentFactory::createOne(['name' => 'CaseFlowPinsAssign']);
        IndicationRawFactory::createOne(['name' => 'CaseFlowPinsRaw', 'code' => 925_163]);

        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);
        $hospitals = [
            'CaseFlowPinsOwn' => [$viewer, 10],
            'CaseFlowPinsOtherA' => [$other, 10],
            'CaseFlowPinsOtherB' => [$other, 10],
            'CaseFlowPinsOtherSmall' => [$other, 3],
            'CaseFlowPinsOtherNone' => [$other, 0],
        ];
        foreach ($hospitals as $name => [$owner, $cases]) {
            $hospital = HospitalFactory::createOne([
                'name' => $name,
                'state' => $state,
                'dispatchArea' => $area,
                'owner' => $owner,
                'isParticipating' => true,
                'latitude' => 51.0,
                'longitude' => 9.0,
            ]);
            if (0 === $cases) {
                continue;
            }
            $import = ImportFactory::createOne(['name' => $name.'Import', 'hospital' => $hospital, 'createdBy' => $other]);
            AllocationFactory::createMany($cases, [
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $area,
                'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
                'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:20:00'),
            ]);
            $rebuilder->rebuildForImport($import->getId());
        }
        $this->refreshStatisticsMaterializedViews();
        $client->loginUser($viewer);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/case-flow', ['scope' => 'public', 'period' => 'last_12_months']);

        $this->assertResponseIsSuccessful();
        $pins = [];
        foreach ($this->mapPayload($crawler)['destinationHospitals'] as $pin) {
            $pins[$pin['name']] = [$pin['caseCount'], $pin['sharePercent']];
        }
        ksort($pins);
        // 10 / 33 = 30.3 %.
        self::assertSame([
            'CaseFlowPinsOtherA' => [null, null],
            'CaseFlowPinsOtherB' => [null, null],
            'CaseFlowPinsOtherNone' => [null, null],
            'CaseFlowPinsOtherSmall' => [null, null],
            'CaseFlowPinsOwn' => [10, 30.3],
        ], $pins);
        $this->assertSelectorExists('[data-testid="stats-geo-map-pin-figures-own-only"]');
    }

    public function testHospitalScopeShowsCompactOriginAndIsochroneLayerToggles(): void
    {
        $client = self::createClient();
        $user = UserFactory::new()->asAdmin()->create();
        $client->loginUser($user);

        $state = StateFactory::createOne(['name' => 'CaseFlowIsoState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'CaseFlowIsoDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'CaseFlowIsoKlinik',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            'owner' => $user,
            'createdBy' => $user,
            'latitude' => 50.1109,
            'longitude' => 8.6821,
        ]);

        SpecialityFactory::createOne(['name' => 'CaseFlowIsoSpec']);
        DepartmentFactory::createOne(['name' => 'CaseFlowIsoDept']);
        AssignmentFactory::createOne(['name' => 'CaseFlowIsoAssign']);
        IndicationRawFactory::createOne(['name' => 'CaseFlowIsoRaw', 'code' => 912_605]);

        $import = ImportFactory::createOne(['name' => 'CaseFlowIsoImport', 'hospital' => $hospital, 'createdBy' => $user]);
        AllocationFactory::createMany(12, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:12:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $store = self::getContainer()->get(HospitalIsochroneFileStore::class);
        $store->writeForHospital($hospital, [
            'type' => 'FeatureCollection',
            'features' => [
                [
                    'type' => 'Feature',
                    'properties' => ['value' => 600],
                    'geometry' => [
                        'type' => 'Polygon',
                        'coordinates' => [[[8.66, 50.09], [8.70, 50.09], [8.70, 50.13], [8.66, 50.13], [8.66, 50.09]]],
                    ],
                ],
                [
                    'type' => 'Feature',
                    'properties' => ['value' => 1200],
                    'geometry' => [
                        'type' => 'Polygon',
                        'coordinates' => [[[8.62, 50.06], [8.74, 50.06], [8.74, 50.16], [8.62, 50.16], [8.62, 50.06]]],
                    ],
                ],
            ],
        ]);
        $isochronePath = $store->pathFor($hospital);

        try {
            $crawler = $client->request(Request::METHOD_GET, '/statistics/case-flow', [
                'scope' => 'hospital',
                'hospital' => (string) $hospital->getId(),
                'period' => 'last_12_months',
            ]);

            $this->assertResponseIsSuccessful();
            $map = $this->mapPayload($crawler);
            self::assertContains('originChoropleth', $map['compactLayers']);
            self::assertContains('isochroneBands', $map['compactLayers']);
            self::assertArrayHasKey('isochrone', $map);
            // The isochrones are in the page once, in the map's payload; the charts do not carry them (#2334).
            $chartsJson = (string) $crawler->filter('[data-controller="case-flow-charts"]')->attr('data-case-flow-charts-payload-value');
            self::assertSame(['mode', 'originBar', 'transportTime'], array_keys(json_decode(html_entity_decode($chartsJson, ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR)));
            $this->assertSelectorExists('[data-testid="stats-geo-map-layer-origin"][checked]');
            $this->assertSelectorExists('[data-testid="stats-geo-map-layer-isochrones"][checked]');
            $this->assertSelectorNotExists('[data-testid="stats-geo-map-layer-destinations"]');
            $this->assertSelectorNotExists('[data-testid="stats-geo-map-layer-hospital"]');
        } finally {
            if (is_file($isochronePath)) {
                unlink($isochronePath);
            }
        }
    }

    /**
     * Area A with hospitals A1 and A2, area B with B1, B2 and B3; each hospital receives 10 cases from area A.
     */
    private function seedDispatchAreaWithTwoOwnHospitals(): int
    {
        $creator = UserFactory::createOne(['username' => 'case-flow-withheld-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'CaseFlowWithheldState']);
        $areaA = DispatchAreaFactory::createOne(['name' => 'CaseFlowWithheldA', 'state' => $state]);
        $areaB = DispatchAreaFactory::createOne(['name' => 'CaseFlowWithheldB', 'state' => $state]);
        SpecialityFactory::createOne(['name' => 'CaseFlowWithheldSpec']);
        DepartmentFactory::createOne(['name' => 'CaseFlowWithheldDept']);
        AssignmentFactory::createOne(['name' => 'CaseFlowWithheldAssign']);
        IndicationRawFactory::createOne(['name' => 'CaseFlowWithheldRaw', 'code' => 925_161]);

        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);
        foreach (['A1' => $areaA, 'A2' => $areaA, 'B1' => $areaB, 'B2' => $areaB, 'B3' => $areaB] as $name => $location) {
            $hospital = HospitalFactory::createOne([
                'name' => 'CaseFlowWithheld'.$name,
                'state' => $state,
                'dispatchArea' => $location,
                'owner' => $creator,
                'latitude' => 51.0,
                'longitude' => 9.0,
            ]);
            $import = ImportFactory::createOne(['name' => 'CaseFlowWithheldImport'.$name, 'hospital' => $hospital, 'createdBy' => $creator]);
            AllocationFactory::createMany(10, [
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $areaA,
                'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
                'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:20:00'),
            ]);
            $rebuilder->rebuildForImport($import->getId());
        }
        $this->refreshStatisticsMaterializedViews();

        return (int) $areaA->getId();
    }

    /**
     * @return list<string>
     */
    private function scopePrimaryMenuLabels(Crawler $crawler): array
    {
        return $crawler
            ->filter('[data-testid="stats-analysis-context-scope-group"] option')
            ->each(static fn (Crawler $node): string => trim($node->text()));
    }

    /**
     * The payload of the case flow map (`geographic_map/_map.html.twig`).
     *
     * @return array<string, mixed>
     */
    private function mapPayload(Crawler $crawler): array
    {
        $json = (string) $crawler->filter('[data-geo-map-payload-value]')->first()->attr('data-geo-map-payload-value');

        return json_decode(html_entity_decode($json, ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
    }
}
