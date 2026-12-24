<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Controller\Allocations;

use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * What the list page adds to the filters: the drawer, the selected values and the badges of active filters.
 * Which rows a filter keeps is tested in ListAllocationsQueryFiltersTest (#1348).
 */
final class ListAllocationsFiltersTest extends ListAllocationsControllerTestCase
{
    public function testTheFilterDrawerKeepsTheSortingAndDropsThePaging(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();
        AllocationFactory::createOne();

        $client->request(Request::METHOD_GET, '/explore/allocation?limit=50&sortBy=age&orderBy=asc&cursor=abc&page=2');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#allocation-filter-drawer-accordion');
        self::assertSelectorExists('[data-testid="allocation-filters-drawer"]');
        self::assertSelectorExists('[data-testid="allocation-filter-section-geography"]');
        self::assertSelectorExists('#allocation-filters .offcanvas-footer');
        self::assertSelectorExists('[data-testid="allocation-filters-cancel"]');
        self::assertSelectorExists('[data-testid="allocation-filters-apply"]');
        self::assertSelectorExists('[data-testid="allocation-filters-reset"].btn');
        self::assertSelectorNotExists('[data-testid="allocation-filters-reset"].btn-outline-secondary');
        self::assertSelectorExists('#allocation-filter-form input[type="hidden"][name="sortBy"][value="age"]');
        self::assertSelectorExists('#allocation-filter-form input[type="hidden"][name="orderBy"][value="asc"]');
        self::assertSelectorNotExists('#allocation-filter-form input[type="hidden"][name="cursor"]');
        self::assertSelectorNotExists('#allocation-filter-form input[type="hidden"][name="page"]');
    }

    public function testTheOptionalRelationSelectsShowTheChosenPresence(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();
        AllocationFactory::createOne(['infection' => null, 'occasion' => null, 'secondaryTransport' => null]);

        $client->request(Request::METHOD_GET, '/explore/allocation?infection=none&occasion=none&secondaryIndication=none&secondaryTransport=any&limit=50');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('select[name="infection"] option[value=""]', 'All allocations');
        self::assertSelectorExists('select[name="infection"] option[disabled]');
        self::assertSelectorExists('select[name="infection"] option[value="none"][selected]');
        self::assertSelectorExists('select[name="occasion"] option[value="none"][selected]');
        self::assertSelectorTextContains('select[name="secondaryIndication"] option[value=""]', 'All secondary indications');
        self::assertSelectorExists('select[name="secondaryIndication"] option[value="none"][selected]');
        self::assertSelectorExists('select[name="secondaryTransport"] option[value="any"][selected]');
    }

    public function testCharacteristicsOfferAllYesAndNo(): void
    {
        // #2822: "no" stays selected.
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();
        AllocationFactory::createOne();

        $client->request(Request::METHOD_GET, '/explore/allocation?requiresResus=0&isShock=1&departmentWasClosed=0&limit=50');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="allocation-filter-requires-resus"] option[value="0"][selected]');
        self::assertSelectorExists('[data-testid="allocation-filter-is-shock"] option[value="1"][selected]');
        self::assertSelectorExists('[data-testid="allocation-filter-department-was-closed"] option[value="0"][selected]');
        self::assertSelectorExists('[data-testid="allocation-filter-requires-cathlab"] option[value=""]');
        self::assertSelectorNotExists('[data-testid="allocation-filter-requires-cathlab"] option[selected]');
    }

    public function testInvalidFilterValuesAreDroppedSilently(): void
    {
        // #2874: an invalid value sets no filter; valid values next to it stay.
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();
        AllocationFactory::createOne();

        $client->request(Request::METHOD_GET, '/explore/allocation?requiresResus=2&isShock=abc&page=0&limit=500&sortBy=unknown&isPregnant=1');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="allocation-filter-requires-resus"] option[selected]');
        self::assertSelectorNotExists('[data-testid="allocation-filter-is-shock"] option[selected]');
        self::assertSelectorExists('[data-testid="allocation-filter-is-pregnant"] option[value="1"][selected]');
    }

    public function testActiveFiltersAreShownAsTranslatedBadges(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();
        $import = ImportFactory::createOne(['name' => 'Badge import']);
        $assignment = AssignmentFactory::find(['name' => 'Test Assignment']);
        $occasion = OccasionFactory::find(['name' => 'Test Occasion']);
        AllocationFactory::createOne(['import' => $import]);

        $crawler = $client->request(Request::METHOD_GET, sprintf(
            '/explore/allocation?importId=%d&transportType=G&closureAtAssignment=unknown&assignment=%d&occasion=%d&tier=%s&location=%s&size=%s&urgency=%d&requiresResus=1&createdFrom=2025-01-01&createdUntil=2025-12-31&limit=50',
            $import->getId(),
            $assignment->getId(),
            $occasion->getId(),
            HospitalTier::FULL->value,
            HospitalLocation::URBAN->value,
            HospitalSize::LARGE->value,
            AllocationUrgency::EMERGENCY->value,
        ));

        self::assertResponseIsSuccessful();
        $badges = $crawler->filter('.badge.bg-blue-lt')->each(static fn ($badge): string => trim((string) preg_replace('/\s+/', ' ', $badge->text())));
        self::assertContains('Transport type: Ground', $badges);
        self::assertContains(sprintf('Import: %d', $import->getId()), $badges);
        self::assertContains('According to closure data: No closure data', $badges);
        $filterAlert = $crawler->filter('.alert.alert-info')->text();
        self::assertStringContainsString('Test Assignment', $filterAlert);
        self::assertStringContainsString('Test Occasion', $filterAlert);
        self::assertStringContainsString('Tier: Full Tier', $filterAlert);
        self::assertStringContainsString('Location: Urban Location', $filterAlert);
        self::assertStringContainsString('Size (Beds): Large Size', $filterAlert);
        self::assertStringContainsString('Urgency: SC1 (Emergency care)', $filterAlert);
        self::assertStringContainsString('Resuscitation room requested: Yes', $filterAlert);
        self::assertStringContainsString('01.01.2025', $filterAlert);
        self::assertStringContainsString('31.12.2025', $filterAlert);
        $page = $crawler->text();
        self::assertStringNotContainsString('allocation.urgency.', $page);
        self::assertStringNotContainsString('closure_at_assignment', $page);
        self::assertStringNotContainsString('label.importId', $page);
        self::assertStringNotContainsString('stats.analysis_explorer', $page);
        self::assertStringNotContainsString('T00:00:00', $page);
        self::assertSame('2025-01-01', $crawler->filter('[data-testid="allocation-filter-created-from"]')->attr('value'));
        self::assertSame('2025-12-31', $crawler->filter('[data-testid="allocation-filter-created-until"]')->attr('value'));
        self::assertSelectorNotExists('[data-testid="allocation-filter-created-at-range"]');
    }

    public function testDepartmentWasClosedAllocationShowsRowHighlightAndIndicator(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();

        AllocationFactory::createOne(['departmentWasClosed' => true]);
        AllocationFactory::createOne(['departmentWasClosed' => false]);

        $crawler = $client->request(
            Request::METHOD_GET,
            '/explore/allocation?limit=50'
        );

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('tr.allocation-row-department-closed');
        self::assertSelectorExists('[data-testid="department-was-closed-indicator"]');
        self::assertCount(1, $crawler->filter('tr.allocation-row-department-closed'));
    }

    /**
     * The drawer submits every field, empty ones as '' (closureAtAssignment included): two allocations of
     * one urgency, one of another; filtering by the second urgency through the form must return that one.
     */
    public function testSubmittingTheFilterFormWithEmptyFieldsFiltersTheList(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();
        AllocationFactory::createMany(2, ['urgency' => AllocationUrgency::EMERGENCY]);
        $matching = AllocationFactory::createOne(['urgency' => AllocationUrgency::INPATIENT]);

        $crawler = $client->request(Request::METHOD_GET, '/explore/allocation?limit=50');
        $form = $crawler->filter('#allocation-filter-form')->form();
        self::assertSame('', $form->getValues()['closureAtAssignment']);

        $crawler = $client->submit($form, ['urgency' => (string) AllocationUrgency::INPATIENT->value]);

        self::assertResponseIsSuccessful();
        self::assertSame([$matching->getPublicIdString()], $this->extractAllocationIds($crawler));
    }

    /**
     * An empty legacy hospitalScope means no scope: the administrator still sees both allocations.
     */
    public function testEmptyHospitalScopeIsTreatedAsNoScope(): void
    {
        $client = $this->createClientAsAdministrator();
        $this->seedDependencies();
        $allocations = AllocationFactory::createMany(2);

        $crawler = $client->request(Request::METHOD_GET, '/explore/allocation?hospitalScope=&limit=50');

        self::assertResponseIsSuccessful();
        $ids = $this->extractAllocationIds($crawler);
        sort($ids);
        $expected = array_map(static fn ($allocation): string => $allocation->getPublicIdString(), $allocations);
        sort($expected);
        self::assertSame($expected, $ids);
    }
}
