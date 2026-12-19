<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Statistics\Support\RebuildsClosureAnalysis;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Closure event details on data of their own (#2201): these tests build hospitals and closures that the grouped
 * closures of ClosureAnalyticsControllerTest would mix with.
 */
#[ResetDatabase]
final class ClosureAnalyticsEventDetailControllerTest extends WebTestCase
{
    use RebuildsClosureAnalysis;

    public function testCoincidentUngroupedClosuresRenderAsClusterWithSharedDetail(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'Functional Cluster Hospital',
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);
        $speciality = SpecialityFactory::createOne(['name' => 'Functional Cluster Speciality']);
        $departmentA = DepartmentFactory::createOne(['name' => 'Functional Cluster Department A']);
        $departmentB = DepartmentFactory::createOne(['name' => 'Functional Cluster Department B']);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        $connection = self::getContainer()->get(Connection::class);

        foreach ([$departmentA, $departmentB] as $department) {
            $connection->insert('closure_interval', [
                'hospital_id' => $hospital->getId(),
                'import_id' => $import->getId(),
                'speciality_id' => $speciality->getId(),
                'department_id' => $department->getId(),
                'starts_at' => '2026-07-15 10:00:00',
                'ends_at' => '2026-07-15 12:00:00',
                'care_level' => 'emergency',
                'reason' => 'no_bed_capacity',
                'facility_kind' => 'clinic',
                'closure_unit' => 'Cluster unit',
                'source_group_id' => null,
                'source_recorded_at' => '2026-07-15 09:00:00',
                'source_changed_at' => '2026-07-15 09:00:00',
            ]);
        }
        $this->rebuildClosureAnalysis();

        $query = sprintf(
            'scope=hospital&hospital=%d&period=month&year=2026&month=7',
            $hospital->getId(),
        );
        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/details?'.$query.'&columns=startsAt%2Cevent%2CactualMinutes%2Cspecialities%2Cdepartments%2Creasons%2CclosureUnits',
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', 'Cluster');
        $this->assertSelectorExists('[data-testid="stats-closure-intervals"] a.badge.bg-azure-lt.text-azure');
        $this->assertSelectorExists('[data-testid="closure-event-facet-departments"] .dropdown');
        $this->assertSelectorTextContains('[data-testid="closure-event-facet-departments"]', 'Functional Cluster Department A');
        $this->assertSelectorExists('[data-testid="closure-event-facet-departments"] .bg-red-lt');
        $this->assertSelectorTextContains('[data-testid="closure-event-facet-departments"]', 'Emergency care (SK1)');
        $this->assertSelectorTextContains('[data-testid="closure-event-facet-specialities"]', 'Functional Cluster Speciality');
        $this->assertSelectorTextContains('[data-testid="closure-event-facet-reasons"]', 'No bed capacity');
        $this->assertSelectorTextContains('[data-testid="closure-event-facet-closureUnits"]', 'Cluster unit');
        $clusterUrl = $client->getCrawler()
            ->filter('[data-testid="stats-closure-intervals"] a.badge[href*="/statistics/closure-analytics/events/"]')
            ->attr('href');
        self::assertNotNull($clusterUrl);
        self::assertMatchesRegularExpression('#/events/\\d+#', (string) $clusterUrl);

        $client->request(Request::METHOD_GET, $clusterUrl);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="closure-event-title"]', 'Cluster of simultaneous closures');
        $this->assertSelectorNotExists('[data-testid="closure-event-local-groups"]');
        $this->assertSelectorNotExists('[data-testid="closure-event-header-local-group"]');
        $this->assertSelectorCount(2, '[data-testid="closure-event-members"] tbody tr');
        $clusterAllocationsUrl = $client->getCrawler()->filter('[data-testid="closure-event-allocations"]')->attr('href');
        self::assertNotNull($clusterAllocationsUrl);
        self::assertStringContainsString('hospitalFilter='.$hospital->getId(), $clusterAllocationsUrl);
        self::assertStringContainsString('createdFrom=2026-07-15', $clusterAllocationsUrl);
        self::assertStringContainsString('createdUntil=2026-07-15', $clusterAllocationsUrl);

        $client->request(Request::METHOD_GET, '/statistics/closure-analytics/details?'.$query.'&tableView=intervals');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', 'Individual closure intervals');
        $this->assertSelectorCount(2, '[data-testid="stats-closure-event-row"]');
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', 'Functional Cluster Speciality');
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', 'Functional Cluster Department A');
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', 'Functional Cluster Department B');
        $this->assertSelectorTextContains('[data-testid="stats-closure-intervals"]', 'Cluster unit');
        $intervalSortUrl = $client->getCrawler()
            ->filter('[data-testid="stats-closure-intervals"] th a')
            ->last()
            ->attr('href');
        self::assertNotNull($intervalSortUrl);
        self::assertStringContainsString('tableView=intervals', $intervalSortUrl);
        self::assertStringContainsString('scope=hospital', $intervalSortUrl);
        self::assertStringContainsString('period=month', $intervalSortUrl);

        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/timeline/frame?'.$query.'&timeline_grain=day&timeline_from=2026-07-15',
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.closure-timeline-segment--cluster');
        $timelineUrl = $client->getCrawler()->filter('.closure-timeline-segment')->first()->attr('href');
        self::assertNotNull($timelineUrl);
        self::assertStringContainsString('/statistics/closure-analytics/events/', $timelineUrl);
    }

    public function testEventDetailTimelineLinksSameDayDepartmentContext(): void
    {
        $client = self::createClient();
        $user = $this->loginAsClosureBetaUser($client);
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'Same Day Context Hospital',
            'state' => $state,
            'dispatchArea' => $dispatch,
        ]);
        $speciality = SpecialityFactory::createOne(['name' => 'Same Day Speciality']);
        $department = DepartmentFactory::createOne(['name' => 'Same Day Department']);
        $otherDepartment = DepartmentFactory::createOne(['name' => 'Other Day Department']);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        $connection = self::getContainer()->get(Connection::class);

        $connection->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $import->getId(),
            'speciality_id' => $speciality->getId(),
            'department_id' => $department->getId(),
            'starts_at' => '2026-08-12 10:00:00',
            'ends_at' => '2026-08-12 12:00:00',
            'care_level' => 'emergency',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => 'Context unit',
            'source_group_id' => 'same-day-group',
            'source_recorded_at' => '2026-08-12 09:00:00',
            'source_changed_at' => '2026-08-12 09:00:00',
        ]);
        $connection->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $import->getId(),
            'speciality_id' => $speciality->getId(),
            'department_id' => $department->getId(),
            'starts_at' => '2026-08-12 14:00:00',
            'ends_at' => '2026-08-12 16:00:00',
            'care_level' => 'emergency',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => 'Context unit',
            'source_group_id' => null,
            'source_recorded_at' => '2026-08-12 13:00:00',
            'source_changed_at' => '2026-08-12 13:00:00',
        ]);
        $connection->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $import->getId(),
            'speciality_id' => $speciality->getId(),
            'department_id' => $otherDepartment->getId(),
            'starts_at' => '2026-08-12 18:00:00',
            'ends_at' => '2026-08-12 19:00:00',
            'care_level' => 'emergency',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'closure_unit' => 'Context unit',
            'source_group_id' => null,
            'source_recorded_at' => '2026-08-12 17:00:00',
            'source_changed_at' => '2026-08-12 17:00:00',
        ]);
        $this->rebuildClosureAnalysis();

        $eventKey = rawurlencode((string) $this->closureEventId((int) $hospital->getId(), 'same-day-group'));
        $client->request(
            Request::METHOD_GET,
            '/statistics/closure-analytics/events/'.$eventKey.'?scope=public&period=all',
        );
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="closure-timeline-context"]');
        $this->assertSelectorExists('[data-testid="closure-timeline-context-legend"]');
        $this->assertSelectorTextContains('[data-testid="closure-timeline-context-legend"]', 'Other individual closure');
        $contextUrl = $client->getCrawler()->filter('[data-testid="closure-timeline-context"]')->attr('href');
        self::assertNotNull($contextUrl);
        self::assertStringContainsString('/statistics/closure-analytics/intervals/', $contextUrl);
        self::assertSelectorTextNotContains('[data-testid="closure-event-timeline"]', 'Other Day Department');

        $client->request(Request::METHOD_GET, $contextUrl);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="closure-event-title"]', 'Same Day Department');
        $this->assertSelectorTextContains('body', '14:00');
    }

    /**
     * #1021: German readers see a German weekday and the urgency as "Notfallversorgung (SK1)", shortened to "SK1"
     * on very narrow screens. 12 August 2026 is a Wednesday.
     */
    public function testEventDetailShowsGermanWeekdayAndUrgencyWithSkCode(): void
    {
        $client = self::createClient();
        $user = UserFactory::createOne(['roles' => [UserRole::USER, UserRole::PARTICIPANT]]);
        $client->followRedirects(true);
        $client->loginUser($user);
        $hospital = HospitalFactory::createOne(['name' => 'Weekday Hospital']);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        self::getContainer()->get(Connection::class)->insert('closure_interval', [
            'hospital_id' => $hospital->getId(),
            'import_id' => $import->getId(),
            'speciality_id' => SpecialityFactory::createOne()->getId(),
            'department_id' => DepartmentFactory::createOne(['name' => 'Weekday Department'])->getId(),
            'starts_at' => '2026-08-12 10:00:00',
            'ends_at' => '2026-08-12 12:00:00',
            'care_level' => 'emergency',
            'reason' => 'no_bed_capacity',
            'facility_kind' => 'clinic',
            'source_group_id' => 'weekday-group',
            'source_recorded_at' => '2026-08-12 09:00:00',
            'source_changed_at' => '2026-08-12 09:00:00',
        ]);
        $this->rebuildClosureAnalysis();

        $eventKey = rawurlencode((string) $this->closureEventId((int) $hospital->getId(), 'weekday-group'));
        $crawler = $client->request(Request::METHOD_GET, '/statistics/closure-analytics/events/'.$eventKey.'?scope=public&period=all', server: ['HTTP_ACCEPT_LANGUAGE' => 'de']);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('[data-testid="closure-event-timeline"]', 'Mittwoch, 12.08.2026');
        $this->assertSelectorTextContains('[data-testid="closure-event-timeline"]', 'Notfallversorgung (SK1)');
        $short = $crawler->filter('[data-testid="closure-event-timeline"] .d-sm-none');
        self::assertGreaterThan(0, $short->count());
        self::assertSame('SK1', $short->first()->text());
        self::assertSame('Notfallversorgung (SK1)', $short->first()->attr('title'));
    }

    private function loginAsClosureBetaUser(KernelBrowser $client): User
    {
        $user = UserFactory::createOne([
            'roles' => [UserRole::USER, UserRole::PARTICIPANT],
        ]);
        $client->followRedirects(true);
        $client->loginUser($user);

        return $user;
    }
}
