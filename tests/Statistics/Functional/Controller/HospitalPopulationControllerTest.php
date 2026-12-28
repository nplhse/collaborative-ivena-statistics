<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalSize;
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
use App\Tests\Support\Security\InteractsWithAuthenticatedUser;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class HospitalPopulationControllerTest extends WebTestCase
{
    use InteractsWithAuthenticatedUser;

    public function testDefaultUrlRendersParticipationSection(): void
    {
        $client = self::createClient();
        $this->seedHospitals();
        $this->loginAsRoleUser($client);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/hospital-population');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-hospital-population-tabs"]');
        $this->assertSelectorExists('[data-testid="stats-hospital-population-tab-participation"]');
        $this->assertSelectorExists('[data-testid="stats-hospital-population-tab-coverage"]');
        $this->assertSelectorExists('[data-testid="stats-hospital-population-tab-beds"]');
        $this->assertSelectorExists('[data-testid="stats-hospital-population-tab-allocations"]');
        $this->assertSelectorExists('[data-testid="stats-hospital-population-participation"]');
        $this->assertSelectorExists('[data-testid="stats-hospital-population-dispatch-areas-kpi"]');
        $this->assertSelectorExists('[data-testid="stats-hospital-population-map"]');
        $this->assertSelectorTextSame('template[data-hospital-population-map-target="error"]', 'The map could not be loaded. Reload the page to try again.');
        $this->assertSelectorExists('.hospital-population-map-frame');
        $this->assertSelectorNotExists('.case-flow-map-square');
        $this->assertSelectorExists('[data-testid="stats-hospital-population-regional-coverage"]');
        $this->assertSelectorExists('[data-sort="sort-dispatch-area"]');
        $this->assertSelectorNotExists('[data-sort="sort-state"]');
        $this->assertSelectorNotExists('.sort-state');
        self::assertSame(
            ['Dispatch area', 'All', 'Participants', 'Coverage'],
            $crawler->filter('[data-testid="stats-hospital-population-regional-coverage"] thead th')->each(
                static fn ($node): string => trim($node->text()),
            ),
        );
        self::assertGreaterThan(
            0,
            $crawler->filter('[data-testid="stats-hospital-population-map"]')->closest('.col-lg-6')->count(),
        );
        self::assertGreaterThan(
            0,
            $crawler->filter('[data-testid="stats-hospital-population-regional-coverage"]')->closest('.col-lg-6')->count(),
        );
        $this->assertSelectorNotExists('[data-testid="stats-hospital-population-coverage"]');
        $this->assertSelectorNotExists('[data-testid="stats-hospital-population-beds"]');
        $this->assertSelectorNotExists('[data-testid="stats-hospital-population-allocation-basis"]');
        self::assertSame('page', $crawler->filter('[data-testid="stats-hospital-population-tab-participation"]')->attr('aria-current'));

        $client->request(Request::METHOD_GET, '/statistics/hospital-population/participation');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-hospital-population-participation"]');
    }

    public function testCoverageSectionRendersRepresentativityTables(): void
    {
        $client = self::createClient();
        $this->seedHospitals();
        $this->loginAsRoleUser($client);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/hospital-population/coverage');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-hospital-population-coverage"]');
        $this->assertSelectorExists('[data-testid="stats-hospital-population-coverage-tier"]');
        $this->assertSelectorExists('[data-testid="stats-hospital-population-coverage-size"]');
        $this->assertSelectorExists('[data-testid="stats-hospital-population-coverage-location"]');
        $this->assertSelectorExists('[data-testid="stats-hospital-population-coverage-state"]');
        self::assertGreaterThan(
            0,
            $crawler->filter('[data-testid="stats-hospital-population-coverage-tier"]')->closest('.col-12')->count(),
        );
        self::assertSame(
            [
                'Coverage by location and tier',
                'Coverage by size and tier',
                'Distribution by tier',
            ],
            array_slice(
                $crawler->filter('[data-testid="stats-hospital-population-coverage"] .card-title')->each(
                    static fn ($node): string => trim($node->text()),
                ),
                0,
                3,
            ),
        );
        $this->assertSelectorTextNotContains(
            '[data-testid="stats-hospital-population-coverage"]',
            'Positive delta indicates overrepresentation',
        );
        $this->assertSelectorExists('.visually-hidden:contains("versus the population share")');
        $this->assertSelectorNotExists('[data-testid="stats-hospital-population-participation"]');
        $this->assertSelectorNotExists('[data-controller="hospital-population-charts"]');
        self::assertSame('page', $crawler->filter('[data-testid="stats-hospital-population-tab-coverage"]')->attr('aria-current'));
    }

    public function testBedsSectionRendersMatrixAndBoxPlots(): void
    {
        $client = self::createClient();
        $this->seedHospitals();
        $this->loginAsRoleUser($client);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/hospital-population/beds');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-hospital-population-beds"]');
        $this->assertSelectorExists('[data-testid="stats-hospital-population-beds-matrix"]');
        self::assertSame(
            [
                'Beds by tier',
                'Beds by location',
                'Beds – descriptive statistics',
            ],
            $crawler->filter('[data-testid="stats-hospital-population-beds"] .card-title')->each(
                static fn ($node): string => trim($node->text()),
            ),
        );
        $this->assertSelectorExists('[data-controller="hospital-population-charts"]');
        // #2356: each box plot has its own PNG download.
        self::assertSame(
            ['Beds by tier – All', 'Beds by tier – Participants', 'Beds by location – All', 'Beds by location – Participants'],
            $crawler->filter('[data-testid="stats-hospital-population-beds"] [data-controller="chart-download"]')->each(
                static fn ($node): string => (string) $node->attr('data-chart-download-title-value'),
            ),
        );
        self::assertCount(4, $crawler->filter('[data-testid="stats-hospital-population-beds"] [data-testid="chart-card-download"]'));
        $this->assertSelectorNotExists('[data-testid="stats-hospital-population-allocation-basis"]');
        $this->assertSelectorNotExists('[data-testid="stats-hospital-population-participation"]');
        self::assertSame('page', $crawler->filter('[data-testid="stats-hospital-population-tab-beds"]')->attr('aria-current'));
    }

    public function testAllocationsSectionRendersChartsAndCrossTables(): void
    {
        $client = self::createClient();
        $this->seedHospitals();
        $this->loginAsRoleUser($client);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/hospital-population/allocations');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="stats-hospital-population-allocation-basis"]');
        self::assertNull($crawler->filter('[data-testid="stats-hospital-population-allocation-basis"]')->attr('class'));
        $this->assertSelectorTextContains(
            '[data-testid="stats-hospital-population-allocation-basis"]',
            'Allocations by tier',
        );
        $this->assertSelectorTextNotContains(
            '[data-testid="stats-hospital-population-allocation-basis"]',
            'Descriptive summary of allocations per participating hospital',
        );
        $this->assertSelectorExists('[data-controller="hospital-population-charts"]');
        self::assertCount(3, $crawler->filter('[data-testid="stats-hospital-population-allocation-basis"] [data-testid="chart-card-download"]'));
        $this->assertSelectorNotExists('[data-testid="stats-hospital-population-beds"]');
        $this->assertSelectorNotExists('[data-testid="stats-hospital-population-participation"]');
        self::assertSame('page', $crawler->filter('[data-testid="stats-hospital-population-tab-allocations"]')->attr('aria-current'));
    }

    public function testAllocationCellOfASingleForeignHospitalIsHiddenFromUsersButShownToAdministrators(): void
    {
        $client = self::createClient();
        $this->seedHospitalWithAllocations(12);
        $this->loginAsRoleUser($client);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/hospital-population/allocations');

        $this->assertResponseIsSuccessful();
        $cells = $crawler->filter('[data-testid="stats-hospital-population-allocation-cell-suppressed"]')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertSame(['< 3 hospitals', '< 3 hospitals'], $cells);
        $this->assertSelectorExists('[data-testid="stats-cell-suppression-note"]');
        $payload = json_decode((string) $crawler->filter('[data-controller="hospital-population-charts"]')->attr('data-hospital-population-charts-payload-value'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([0, 0, null], $payload['allocationByTier']['series'][0]['data']);
        self::assertSame([null, null, '< 3 hospitals'], $payload['allocationByTier']['suppressedLabels']);

        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]));
        $crawler = $client->request(Request::METHOD_GET, '/statistics/hospital-population/allocations');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-testid="stats-hospital-population-allocation-cell-suppressed"]');
        $this->assertSelectorNotExists('[data-testid="stats-cell-suppression-note"]');
        $payload = json_decode((string) $crawler->filter('[data-controller="hospital-population-charts"]')->attr('data-hospital-population-charts-payload-value'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame([0, 0, 12], $payload['allocationByTier']['series'][0]['data']);
    }

    public function testLegacyCharacteristicsUrlRedirectsToBeds(): void
    {
        $client = self::createClient();
        $this->loginAsRoleUser($client);

        $client->request(Request::METHOD_GET, '/statistics/hospital-population/characteristics');

        $this->assertResponseRedirects('/statistics/hospital-population/beds');
    }

    public function testUnknownSectionReturnsNotFound(): void
    {
        $client = self::createClient();
        $this->loginAsRoleUser($client);

        $client->request(Request::METHOD_GET, '/statistics/hospital-population/foobar');

        $this->assertResponseStatusCodeSame(404);
    }

    public function testCategoriesAreNamedInTheLanguageOfTheUser(): void
    {
        $client = self::createClient();
        $this->seedHospitals();
        HospitalFactory::createOne(['tier' => null, 'size' => HospitalSize::MEDIUM, 'location' => HospitalLocation::MIXED]);
        $client->loginUser(UserFactory::createOne(['roles' => ['ROLE_USER'], 'locale' => 'de']));

        $crawler = $client->request(Request::METHOD_GET, '/statistics/hospital-population/coverage');

        $names = static fn (string $table): array => $crawler
            ->filter(sprintf('[data-testid="stats-hospital-population-coverage-%s"] tbody tr td:first-child', $table))
            ->each(static fn ($node): string => trim((string) $node->text()));
        self::assertSame(['Basisversorgung', 'Erweiterte Versorgung', 'Umfassende Versorgung', 'Unbekannt'], $names('tier'));
        self::assertSame(['Klein', 'Mittel', 'Groß'], $names('size'));
        self::assertSame(['Ländlich', 'Gemischt', 'Städtisch'], $names('location'));
    }

    private function seedHospitals(): void
    {
        $state = StateFactory::createOne(['name' => 'HpCtrlState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'HpCtrlDispatch', 'state' => $state]);
        HospitalFactory::createOne([
            'name' => 'HpCtrlParticipant',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'size' => HospitalSize::LARGE,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            'beds' => 400,
            'isParticipating' => true,
        ]);
        HospitalFactory::createOne([
            'name' => 'HpCtrlReference',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'size' => HospitalSize::SMALL,
            'tier' => HospitalTier::BASIC,
            'location' => HospitalLocation::RURAL,
            'beds' => 80,
            'isParticipating' => false,
        ]);
    }

    private function seedHospitalWithAllocations(int $allocations): void
    {
        $state = StateFactory::createOne(['name' => 'HpCtrlAllocState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'HpCtrlAllocDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'HpCtrlAllocHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'size' => HospitalSize::LARGE,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            'beds' => 400,
            'isParticipating' => true,
        ]);
        SpecialityFactory::createOne(['name' => 'HpCtrlAllocSpec']);
        DepartmentFactory::createOne(['name' => 'HpCtrlAllocDept']);
        AssignmentFactory::createOne(['name' => 'HpCtrlAllocAssign']);
        IndicationRawFactory::createOne(['name' => 'HpCtrlAllocRaw', 'code' => 912_602]);
        $import = ImportFactory::createOne([
            'name' => 'HpCtrlAllocImport',
            'hospital' => $hospital,
            'createdBy' => UserFactory::createOne(['username' => 'hp-ctrl-alloc']),
        ]);
        AllocationFactory::createMany($allocations, [
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'createdAt' => new \DateTimeImmutable('2026-03-01 08:00:00'),
            'arrivalAt' => new \DateTimeImmutable('2026-03-01 08:30:00'),
        ]);

        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($import->getId());
    }
}
