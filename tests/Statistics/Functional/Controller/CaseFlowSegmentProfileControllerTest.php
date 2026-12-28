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
use App\Tests\Support\MaterializedView\RefreshesStatisticsMaterializedViewsTrait;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
#[Group('materialized-view')]
final class CaseFlowSegmentProfileControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use RefreshesStatisticsMaterializedViewsTrait;

    public function testHospitalTravelBandUrgencyFrameStaysInsideHospitalScope(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $client = self::createClient();
        $user = UserFactory::new()->asAdmin()->create();
        $client->loginUser($user);

        $state = StateFactory::createOne(['name' => 'GeoSegHospitalState']);
        $home = DispatchAreaFactory::createOne(['name' => 'GeoSegHospitalHome', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'GeoSegHospitalKlinik',
            'state' => $state,
            'dispatchArea' => $home,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            'owner' => $user,
            'createdBy' => $user,
        ]);

        $this->seedCatalog();
        $import = ImportFactory::createOne(['name' => 'GeoSegHospitalImport', 'hospital' => $hospital, 'createdBy' => $user]);
        AllocationFactory::createMany(12, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $home,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:15:00'),
        ]);
        AllocationFactory::createMany(5, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $home,
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::INPATIENT,
            'createdAt' => new \DateTimeImmutable('2026-04-02 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-02 09:05:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $query = [
            'scope' => 'hospital',
            'hospital' => (string) $hospital->getId(),
            'period' => 'last_12_months',
            'geo_segment' => 'travel:10_20',
            'geo_profile' => 'urgency',
        ];

        $crawler = $client->request(Request::METHOD_GET, '/statistics/case-flow/segment-profile', $query);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('turbo-frame#stats-case-flow-segment-profile-frame');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-tab-overview"].active');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-tab-urgency"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-tab-gender"]');
        $this->assertSelectorTextSame('[data-testid="stats-case-flow-segment-count"]', '12');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-group-urgency"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-group-gender"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-dimension-table"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-dimension-table"] colgroup');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-reference-col"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-delta-col"]');
        $this->assertSelectorTextContains('[data-testid="stats-case-flow-segment-group-urgency"]', 'SC1 (Emergency care)');
        $this->assertSelectorTextSame('[data-testid="stats-case-flow-segment-group-urgency"] [title="SC1 (Emergency care)"] [aria-hidden]', 'SC1');
        $this->assertSelectorTextContains('[data-testid="stats-case-flow-segment-group-urgency"]', 'SC2 (Inpatient care)');
        $this->assertSelectorTextContains('[data-testid="stats-case-flow-segment-group-urgency"]', 'SC3 (Outpatient care)');
        $this->assertSelectorTextContains('[data-testid="stats-case-flow-segment-group-urgency"]', '+29.4 pp');
        $this->assertSelectorTextContains('[data-testid="stats-case-flow-segment-group-urgency"]', '-29.4 pp');
        // Share differences are descriptive, so they carry no assessment colour (#1230).
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-group-urgency"] span.text-secondary > .visually-hidden');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-group-urgency"] .text-green');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-group-urgency"] .text-red');
        // 100,0 % segment share vs. 70,6 % population share: a difference in percentage points, not a relative change.
        $this->assertSelectorTextNotContains('[data-testid="stats-case-flow-segment-group-urgency"]', '+29.4%');
        $this->assertSelectorTextNotContains('[data-testid="stats-case-flow-segment-group-urgency"]', 'U1');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-kpis"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-median"]');

        $page = $client->request(Request::METHOD_GET, '/statistics/case-flow', $query);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-profile"]');
        $frameSrc = (string) $page->filter('[data-testid="stats-case-flow-segment-profile-frame"]')->attr('src');
        self::assertStringContainsString('/statistics/case-flow/segment-profile', $frameSrc);
        $frameQuery = [];
        parse_str((string) parse_url($frameSrc, PHP_URL_QUERY), $frameQuery);
        self::assertSame('travel:10_20', $frameQuery['geo_segment'] ?? null);
        self::assertSame('urgency', $frameQuery['geo_profile'] ?? null);
        $overviewTabHref = (string) $page->filter('[data-testid="stats-case-flow-segment-tab-overview"]')->attr('href');
        self::assertStringContainsString('geo_profile=overview', $overviewTabHref);
        self::assertSame(
            'stats-case-flow-segment-profile-frame',
            $page->filter('[data-testid="stats-case-flow-segment-tab-overview"]')->attr('data-turbo-frame'),
        );
        $mapJson = (string) $page->filter('[data-geo-map-payload-value]')->first()->attr('data-geo-map-payload-value');
        $map = json_decode(html_entity_decode($mapJson, ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['type' => 'travel_time_band', 'id' => '10_20'], $map['selectedSegment']);
    }

    public function testDispatchAreaOriginUsesCatchmentAndKeepsDrawerInFrameUrl(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $client = self::createClient();
        $user = UserFactory::new()->asAdmin()->create();
        $client->loginUser($user);

        $state = StateFactory::createOne(['name' => 'GeoSegDaState']);
        $areaA = DispatchAreaFactory::createOne(['name' => 'GeoSegDaHome', 'state' => $state]);
        $areaB = DispatchAreaFactory::createOne(['name' => 'GeoSegDaOther', 'state' => $state]);
        $hospitalA = HospitalFactory::createOne([
            'name' => 'GeoSegDaKlinikA',
            'state' => $state,
            'dispatchArea' => $areaA,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            'owner' => $user,
            'createdBy' => $user,
        ]);
        $hospitalB = HospitalFactory::createOne([
            'name' => 'GeoSegDaKlinikB',
            'state' => $state,
            'dispatchArea' => $areaB,
            'tier' => HospitalTier::BASIC,
            'location' => HospitalLocation::RURAL,
            'owner' => $user,
            'createdBy' => $user,
        ]);
        // Third hospital with cases from area A: dispatch area scopes need ScopePrivacyPolicy::MIN_HOSPITALS (3).
        // It lies in area B like Klinik B, so the catchment count of area A stays at Klinik A's 12 cases.
        $hospitalC = HospitalFactory::createOne([
            'name' => 'GeoSegDaKlinikC',
            'state' => $state,
            'dispatchArea' => $areaB,
            'tier' => HospitalTier::BASIC,
            'location' => HospitalLocation::RURAL,
            'owner' => $user,
            'createdBy' => $user,
        ]);

        $this->seedCatalog();
        $importA = ImportFactory::createOne(['name' => 'GeoSegDaImportA', 'hospital' => $hospitalA, 'createdBy' => $user]);
        $importB = ImportFactory::createOne(['name' => 'GeoSegDaImportB', 'hospital' => $hospitalB, 'createdBy' => $user]);
        $importC = ImportFactory::createOne(['name' => 'GeoSegDaImportC', 'hospital' => $hospitalC, 'createdBy' => $user]);

        AllocationFactory::createMany(12, [
            'import' => $importA,
            'hospital' => $hospitalA,
            'state' => $state,
            'dispatchArea' => $areaA,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
        ]);
        AllocationFactory::createMany(4, [
            'import' => $importB,
            'hospital' => $hospitalB,
            'state' => $state,
            'dispatchArea' => $areaA,
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2026-04-02 09:00:00'),
        ]);
        AllocationFactory::createMany(4, [
            'import' => $importC,
            'hospital' => $hospitalC,
            'state' => $state,
            'dispatchArea' => $areaA,
            'gender' => AllocationGender::FEMALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2026-04-02 09:00:00'),
        ]);

        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);
        $rebuilder->rebuildForImport($importA->getId());
        $rebuilder->rebuildForImport($importB->getId());
        $rebuilder->rebuildForImport($importC->getId());
        $this->refreshStatisticsMaterializedViews();

        $query = [
            'scope' => 'dispatch_area:'.$areaA->getId(),
            'period' => 'last_12_months',
            'geo_segment' => 'origin:'.$areaA->getId(),
            'geo_profile' => 'overview',
            'urgency' => '1',
        ];

        $client->request(Request::METHOD_GET, '/statistics/case-flow/segment-profile', $query);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextSame('[data-testid="stats-case-flow-segment-count"]', '12');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-overview"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-group-urgency"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-group-gender"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-group-age"]');

        $page = $client->request(Request::METHOD_GET, '/statistics/case-flow', $query);
        $this->assertResponseIsSuccessful();
        $picker = $page->filter('[data-testid="stats-case-flow-segment-picker"]');
        self::assertSame('origin:'.$areaA->getId(), $picker->filter('option[selected]')->attr('value'));
        $frameSrc = (string) $page->filter('[data-testid="stats-case-flow-segment-profile-frame"]')->attr('src');
        $frameQuery = [];
        parse_str((string) parse_url($frameSrc, PHP_URL_QUERY), $frameQuery);
        self::assertSame('1', (string) ($frameQuery['urgency'] ?? ''));
        self::assertSame('origin:'.$areaA->getId(), $frameQuery['geo_segment'] ?? null);

        $this->assertSelectorExists('[data-testid="stats-analysis-context-scope-group"] option[value="public"]');
        $this->assertSelectorTextContains(
            '[data-testid="stats-analysis-context-scope-group"] option[value="public"]',
            'All allocations',
        );
        $this->assertSelectorExists('[data-testid="stats-analysis-context-form"] input[data-analysis-context-geo]');
    }

    public function testEntireAreaFrameShowsPopulationWhenNoSegmentIsSelected(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $client = self::createClient();
        $user = UserFactory::new()->asAdmin()->create();
        $client->loginUser($user);

        $state = StateFactory::createOne(['name' => 'GeoSegEntireState']);
        $home = DispatchAreaFactory::createOne(['name' => 'GeoSegEntireHome', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'GeoSegEntireKlinik',
            'state' => $state,
            'dispatchArea' => $home,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            'owner' => $user,
            'createdBy' => $user,
        ]);

        $this->seedCatalog();
        $import = ImportFactory::createOne(['name' => 'GeoSegEntireImport', 'hospital' => $hospital, 'createdBy' => $user]);
        AllocationFactory::createMany(12, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $home,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:15:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $client->request(Request::METHOD_GET, '/statistics/case-flow/segment-profile', [
            'scope' => 'hospital',
            'hospital' => (string) $hospital->getId(),
            'period' => 'last_12_months',
            'geo_profile' => 'urgency',
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="stats-case-flow-segment-label"]', 'Entire area');
        $this->assertSelectorTextSame('[data-testid="stats-case-flow-segment-count"]', '12');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-median"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-share"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-group-urgency"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-group-gender"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-dimension-table"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-dimension-table"] colgroup');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-reference-col"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-delta-col"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-empty"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-tab-overview"].active');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-tab-urgency"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-tab-gender"]');

        $client->request(Request::METHOD_GET, '/statistics/case-flow/segment-profile', [
            'scope' => 'hospital',
            'hospital' => (string) $hospital->getId(),
            'period' => 'last_12_months',
            'geo_profile' => 'demographics',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-group-urgency"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-group-gender"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-group-age"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-tab-overview"].active');

        $client->request(Request::METHOD_GET, '/statistics/case-flow/segment-profile', [
            'scope' => 'hospital',
            'hospital' => (string) $hospital->getId(),
            'period' => 'last_12_months',
            'geo_profile' => 'age',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-group-age"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-group-gender"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-tab-age"].active');

        $client->request(Request::METHOD_GET, '/statistics/case-flow/segment-profile', [
            'scope' => 'hospital',
            'hospital' => (string) $hospital->getId(),
            'period' => 'last_12_months',
            'geo_profile' => 'resources',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-group-resources"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-tab-resources"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-group-features"]');

        $client->request(Request::METHOD_GET, '/statistics/case-flow/segment-profile', [
            'scope' => 'hospital',
            'hospital' => (string) $hospital->getId(),
            'period' => 'last_12_months',
            'geo_profile' => 'features',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-group-features"]');
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-tab-features"].active');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-group-resources"]');
        $this->assertSelectorTextContains('[data-testid="stats-case-flow-segment-group-features"]', 'Pregnant');
        $this->assertSelectorTextContains('[data-testid="stats-case-flow-segment-group-features"]', 'Work accident');
        $this->assertSelectorTextContains('[data-testid="stats-case-flow-segment-group-features"]', 'infectious');

        $client->request(Request::METHOD_GET, '/statistics/case-flow/segment-profile', [
            'scope' => 'hospital',
            'hospital' => (string) $hospital->getId(),
            'period' => 'last_12_months',
            'geo_segment' => 'origin:not-a-number',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="stats-case-flow-segment-label"]', 'Entire area');
    }

    public function testEmptyAndSuppressedPopulationsHideDimensionRows(): void
    {
        $client = self::createClient();
        $user = UserFactory::new()->asAdmin()->create();
        $client->loginUser($user);

        $state = StateFactory::createOne(['name' => 'GeoSegEmptyState']);
        $area = DispatchAreaFactory::createOne(['name' => 'GeoSegEmptyHome', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'GeoSegEmptyKlinik',
            'state' => $state,
            'dispatchArea' => $area,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            'owner' => $user,
            'createdBy' => $user,
        ]);

        $this->seedCatalog();
        $import = ImportFactory::createOne(['name' => 'GeoSegEmptyImport', 'hospital' => $hospital, 'createdBy' => $user]);
        AllocationFactory::createMany(5, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $area,
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());

        $client->request(Request::METHOD_GET, '/statistics/case-flow/segment-profile', [
            'scope' => 'hospital',
            'hospital' => (string) $hospital->getId(),
            'period' => 'last_12_months',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-suppressed"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-overview"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-empty"]');

        $client->request(Request::METHOD_GET, '/statistics/case-flow/segment-profile', [
            'scope' => 'hospital',
            'hospital' => (string) $hospital->getId(),
            'period' => 'last_12_months',
            'geo_segment' => 'origin:'.$area->getId(),
            'geo_profile' => 'gender',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-case-flow-segment-suppressed"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-group-gender"]');
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-count"]');
    }

    /**
     * #2516: urgency emergency 25 (3 hospitals), inpatient 6 (one hospital), outpatient 12 (3 hospitals). For a user
     * without own hospitals, inpatient shows "< 3 hospitals" and outpatient is hidden as its complement.
     */
    public function testRestrictedViewerSeesSmallCellsHidden(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $client = self::createClient();
        $creator = UserFactory::createOne(['username' => 'geo-seg-cells-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'GeoSegCellsState']);
        $origin = DispatchAreaFactory::createOne(['name' => 'GeoSegCellsOrigin', 'state' => $state]);
        $this->seedCatalog();

        $rebuilder = self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class);
        $cases = [
            'H1' => [[10, AllocationUrgency::EMERGENCY], [4, AllocationUrgency::OUTPATIENT]],
            'H2' => [[10, AllocationUrgency::EMERGENCY], [4, AllocationUrgency::OUTPATIENT]],
            'H3' => [[5, AllocationUrgency::EMERGENCY], [6, AllocationUrgency::INPATIENT], [4, AllocationUrgency::OUTPATIENT]],
        ];
        foreach ($cases as $name => $groups) {
            $hospital = HospitalFactory::createOne([
                'name' => 'GeoSegCells'.$name,
                'state' => $state,
                'dispatchArea' => $origin,
                'owner' => $creator,
            ]);
            $import = ImportFactory::createOne(['name' => 'GeoSegCellsImport'.$name, 'hospital' => $hospital, 'createdBy' => $creator]);
            foreach ($groups as [$count, $urgency]) {
                AllocationFactory::createMany($count, [
                    'import' => $import,
                    'hospital' => $hospital,
                    'state' => $state,
                    'dispatchArea' => $origin,
                    'urgency' => $urgency,
                    'gender' => AllocationGender::MALE,
                    'createdAt' => new \DateTimeImmutable('2026-04-01 09:00:00'),
                    'arrivalAt' => new \DateTimeImmutable('2026-04-01 09:15:00'),
                ]);
            }
            $rebuilder->rebuildForImport($import->getId());
        }
        $this->refreshStatisticsMaterializedViews();
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER']]));

        $crawler = $client->request(Request::METHOD_GET, '/statistics/case-flow/segment-profile', [
            'scope' => 'public',
            'period' => 'last_12_months',
        ]);

        $this->assertResponseIsSuccessful();
        $urgencyCells = $crawler->filter('[data-testid="stats-case-flow-segment-group-urgency"] tbody tr td:nth-child(2)')
            ->each(static fn ($node): string => trim($node->text()));
        self::assertSame(['25', '< 3 hospitals', 'hidden'], $urgencyCells);
        $this->assertSelectorExists('[data-testid="stats-cell-suppression-note"]');
        // Every case is male: the gender table has no small cell with cases.
        $this->assertSelectorNotExists('[data-testid="stats-case-flow-segment-group-gender"] [data-testid="stats-case-flow-segment-cell-hidden"]');
    }

    private function seedCatalog(): void
    {
        SpecialityFactory::createOne(['name' => 'GeoSegSpec-'.bin2hex(random_bytes(2))]);
        DepartmentFactory::createOne(['name' => 'GeoSegDept-'.bin2hex(random_bytes(2))]);
        AssignmentFactory::createOne(['name' => 'GeoSegAssign-'.bin2hex(random_bytes(2))]);
        IndicationRawFactory::createOne(['name' => 'GeoSegRaw-'.bin2hex(random_bytes(2)), 'code' => random_int(912_800, 912_899)]);
    }
}
